<?php

namespace App\Scim\Http;

use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Scim\Models\WorkspaceScimToken;
use App\Scim\Scim;
use App\Scim\ScimException;
use App\Scim\ScimFilter;
use App\Scim\ScimResources;
use App\Scim\ScimSchemas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScimController extends Controller
{
    public function serviceProviderConfig(Request $request): JsonResponse
    {
        return Scim::json(ScimSchemas::serviceProviderConfig($this->workspace($request)));
    }

    public function resourceTypes(Request $request): JsonResponse
    {
        $types = ScimSchemas::resourceTypes($this->workspace($request));

        return Scim::json(ScimResources::list($types, count($types), 1));
    }

    public function resourceType(Request $request, string $tenant, string $id): JsonResponse
    {
        $type = collect(ScimSchemas::resourceTypes($this->workspace($request)))->first(fn (array $t) => strcasecmp($t['id'], $id) === 0);

        return $type === null ? Scim::error(404, "There's no resource type {$id}. There are User and Group.") : Scim::json($type);
    }

    public function schemas(Request $request): JsonResponse
    {
        $schemas = ScimSchemas::schemas($this->workspace($request));

        return Scim::json(ScimResources::list($schemas, count($schemas), 1));
    }

    public function schema(Request $request, string $tenant, string $id): JsonResponse
    {
        $schema = collect(ScimSchemas::schemas($this->workspace($request)))->first(fn (array $s) => strcasecmp($s['id'], $id) === 0);

        return $schema === null ? Scim::error(404, "There's no schema {$id}.") : Scim::json($schema);
    }

    protected function workspace(Request $request): Workspace
    {
        $workspace = $request->attributes->get('scim.workspace');
        abort_unless($workspace instanceof Workspace, 401);

        return $workspace;
    }

    protected function token(Request $request): WorkspaceScimToken
    {
        $token = $request->attributes->get('scim.token');
        abort_unless($token instanceof WorkspaceScimToken, 401);

        return $token;
    }

    /** @return array<string, mixed> */
    protected function body(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw ScimException::invalidSyntax('The body has to be a JSON object.');
        }

        return $data;
    }

    protected function searchAsQuery(Request $request): void
    {
        $body = $this->body($request);
        $list = fn (mixed $value) => is_array($value) ? implode(',', array_filter($value, 'is_string')) : $value;

        $request->query->replace(array_filter([
            'filter' => ScimFilter::get($body, 'filter'),
            'startIndex' => ScimFilter::get($body, 'startIndex'),
            'count' => ScimFilter::get($body, 'count'),
            'attributes' => $list(ScimFilter::get($body, 'attributes')),
            'excludedAttributes' => $list(ScimFilter::get($body, 'excludedAttributes')),
        ], fn ($value) => is_scalar($value)));
    }

    /** @return array<string, mixed>|null */
    protected function filter(Request $request): ?array
    {
        $filter = $request->query('filter');

        return is_string($filter) && trim($filter) !== '' ? ScimFilter::parse($filter) : null;
    }

    // RFC 7644 §3.4.2.4: startIndex counts from 1.
    /** @return array{0: int, 1: int} */
    protected function page(Request $request): array
    {
        $start = is_numeric($s = $request->query('startIndex')) ? max(1, (int) $s) : 1;
        $count = is_numeric($c = $request->query('count')) ? max(0, min(Scim::MAX_RESULTS, (int) $c)) : 100;

        return [$start, $count];
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    protected function resource(array $resource, int $status = 200): JsonResponse
    {
        $headers = array_filter([
            'Location' => $resource['meta']['location'] ?? null,
            'ETag' => $resource['meta']['version'] ?? null,
        ], fn ($v) => is_string($v));

        return Scim::json($resource, $status, $headers);
    }
}
