<?php

namespace App\Scim\Http;

use App\Scim\Models\ScimGroup;
use App\Scim\Scim;
use App\Scim\ScimException;
use App\Scim\ScimFilter;
use App\Scim\ScimGroups;
use App\Scim\ScimResources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class ScimGroupController extends ScimController
{
    public function index(Request $request): JsonResponse
    {
        $workspace = $this->workspace($request);
        [$start, $count] = $this->page($request);
        $filter = $this->filter($request);
        $members = $this->wantsMembers($request);
        $query = ScimGroup::forWorkspace($workspace)->with('workspace')->orderBy('id');

        if ($filter === null) {
            $total = (clone $query)->count();
            $page = $count === 0 ? collect() : $query->skip($start - 1)->take($count)->get();
            $resources = $page->map(fn (ScimGroup $group) => ScimResources::select(ScimResources::group($group, $members), $request))->values()->all();

            return Scim::json(ScimResources::list($resources, $total, $start));
        }

        if (is_string($name = ScimFilter::equalityOn($filter, 'displayName'))) {
            $query->where('display_name_key', ScimGroup::key($name));
        }
        if (is_string($externalId = ScimFilter::equalityOn($filter, 'externalId'))) {
            $query->where('external_id', $externalId);
        }
        if (is_string($id = ScimFilter::equalityOn($filter, 'id'))) {
            $query->where('uuid', Str::isUuid($id) ? strtolower($id) : '');
        }

        $matching = $query->get()
            ->map(fn (ScimGroup $group) => ScimResources::group($group))
            ->filter(fn (array $resource) => ScimFilter::matches($filter, $resource))
            ->values();
        $resources = $matching->slice($start - 1, $count)
            ->map(function (array $resource) use ($request, $members) {
                if (! $members) {
                    unset($resource['members']);
                }

                return ScimResources::select($resource, $request);
            })->values()->all();

        return Scim::json(ScimResources::list($resources, $matching->count(), $start));
    }

    public function search(Request $request): JsonResponse
    {
        $this->searchAsQuery($request);

        return $this->index($request);
    }

    public function store(Request $request): JsonResponse
    {
        $group = ScimGroups::create($this->workspace($request), $this->body($request));

        return $this->resource(ScimResources::group($group->refresh()), 201);
    }

    public function show(Request $request, string $tenant, string $id): JsonResponse
    {
        return $this->resource(ScimResources::select(ScimResources::group($this->find($request, $id), $this->wantsMembers($request)), $request));
    }

    public function update(Request $request, string $tenant, string $id): JsonResponse
    {
        $group = ScimGroups::replace($this->find($request, $id), $this->body($request));

        return $this->resource(ScimResources::group($group->refresh()));
    }

    public function patch(Request $request, string $tenant, string $id): JsonResponse
    {
        $group = ScimGroups::patch($this->find($request, $id), $this->body($request));

        return $this->resource(ScimResources::select(ScimResources::group($group->refresh(), $this->wantsMembers($request)), $request));
    }

    public function destroy(Request $request, string $tenant, string $id): Response
    {
        ScimGroups::delete($this->find($request, $id));

        return response()->noContent();
    }

    private function wantsMembers(Request $request): bool
    {
        $excluded = is_string($e = $request->query('excludedAttributes')) ? array_map(fn ($a) => strtolower(trim($a)), explode(',', $e)) : [];
        $only = is_string($a = $request->query('attributes')) ? array_map(fn ($a) => strtolower(trim($a)), explode(',', $a)) : [];

        return ! in_array('members', $excluded, true) && ($only === [] || array_filter($only, fn ($a) => str_starts_with($a, 'members')) !== []);
    }

    private function find(Request $request, string $id): ScimGroup
    {
        $workspace = $this->workspace($request);
        $group = Str::isUuid($id) ? ScimGroup::forWorkspace($workspace)->where('uuid', strtolower($id))->first() : null;
        if ($group === null) {
            throw ScimException::notFound("No group here has the id {$id}.");
        }

        return $group->setRelation('workspace', $workspace);
    }
}
