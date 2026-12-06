<?php

namespace App\Scim\Http;

use App\Scim\Models\ScimUser;
use App\Scim\Scim;
use App\Scim\ScimException;
use App\Scim\ScimFilter;
use App\Scim\ScimResources;
use App\Scim\ScimUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class ScimUserController extends ScimController
{
    public function index(Request $request): JsonResponse
    {
        $workspace = $this->workspace($request);
        [$start, $count] = $this->page($request);
        $filter = $this->filter($request);
        $query = ScimUser::forWorkspace($workspace)->with(['user', 'workspace'])->orderBy('id');

        if ($filter === null) {
            $total = (clone $query)->count();
            $page = $count === 0 ? collect() : $query->skip($start - 1)->take($count)->get();
            $resources = $page->map(fn (ScimUser $scim) => ScimResources::select(ScimResources::user($scim), $request))->values()->all();

            return Scim::json(ScimResources::list($resources, $total, $start));
        }

        if (is_string($userName = ScimFilter::equalityOn($filter, 'userName'))) {
            $query->where('user_name_key', ScimUser::key($userName));
        }
        if (is_string($externalId = ScimFilter::equalityOn($filter, 'externalId'))) {
            $query->where('external_id', $externalId);
        }
        if (is_string($id = ScimFilter::equalityOn($filter, 'id'))) {
            $query->where('uuid', Str::isUuid($id) ? strtolower($id) : '');
        }

        $matching = $query->get()
            ->map(fn (ScimUser $scim) => ScimResources::user($scim))
            ->filter(fn (array $resource) => ScimFilter::matches($filter, $resource))
            ->values();
        $resources = $matching->slice($start - 1, $count)->map(fn (array $resource) => ScimResources::select($resource, $request))->values()->all();

        return Scim::json(ScimResources::list($resources, $matching->count(), $start));
    }

    public function search(Request $request): JsonResponse
    {
        $this->searchAsQuery($request);

        return $this->index($request);
    }

    public function store(Request $request): JsonResponse
    {
        $scim = ScimUsers::create($this->workspace($request), $this->body($request));

        return $this->resource(ScimResources::user($scim->refresh()), 201);
    }

    public function show(Request $request, string $tenant, string $id): JsonResponse
    {
        return $this->resource(ScimResources::select(ScimResources::user($this->find($request, $id)), $request));
    }

    public function update(Request $request, string $tenant, string $id): JsonResponse
    {
        $scim = ScimUsers::replace($this->find($request, $id), $this->body($request));

        return $this->resource(ScimResources::user($scim->refresh()));
    }

    public function patch(Request $request, string $tenant, string $id): JsonResponse
    {
        $scim = ScimUsers::patch($this->find($request, $id), $this->body($request));

        return $this->resource(ScimResources::select(ScimResources::user($scim->refresh()), $request));
    }

    public function destroy(Request $request, string $tenant, string $id): Response
    {
        ScimUsers::delete($this->find($request, $id));

        return response()->noContent();
    }

    private function find(Request $request, string $id): ScimUser
    {
        $workspace = $this->workspace($request);
        $scim = Str::isUuid($id) ? ScimUser::forWorkspace($workspace)->where('uuid', strtolower($id))->with('user')->first() : null;
        if ($scim === null) {
            throw ScimException::notFound("No user here has the id {$id}.");
        }

        return $scim->setRelation('workspace', $workspace);
    }
}
