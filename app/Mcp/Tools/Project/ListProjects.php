<?php

namespace App\Mcp\Tools\Project;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\Tools\Tag\TagRefs;
use App\Models\Project;

final class ListProjects extends Tool
{
    public function name(): string
    {
        return 'list_projects';
    }

    public function title(): string
    {
        return 'List projects';
    }

    public function description(): string
    {
        return 'Lists the workspace’s projects. A project groups an app with the databases, caches, storage and websockets it uses, possibly across machines (joined by a private network of their own), and wires their connection settings into the app; it can have environments like Staging copied from Production. Returns each project’s id, name, tags, how many apps and resources it has, and its address. Filter by tags (any of them, or all with match "all").';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Only projects with these tags.', 30),
            'match' => Schema::string('With tags: any (the default) or all of them.', ['any', 'all']),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'tags' => ['sometimes', 'array', 'list', 'max:30'],
            'match' => ['sometimes', 'nullable', 'in:any,all'],
        ]);
        $query = $context->workspace->projects()->with(['nodes:id,project_id,kind', 'tags'])->withCount('environments')->latest();
        $ids = array_map(fn ($tag) => TagRefs::find($context, $tag)->id, $data['tags'] ?? []);
        if ($ids !== [] && ($data['match'] ?? 'any') === 'all') {
            foreach ($ids as $id) {
                $query->whereHas('tags', fn ($q) => $q->where('tags.id', $id));
            }
        } elseif ($ids !== []) {
            $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $ids));
        }

        return [
            'projects' => $query->get()
                ->map(fn (Project $project) => [
                    'id' => $project->uid,
                    'name' => $project->name,
                    'tags' => $project->tags->pluck('name')->all(),
                    'apps' => $project->nodes->where('kind', 'app')->count(),
                    'resources' => $project->nodes->where('kind', '!=', 'app')->count(),
                    'environments' => $project->environments_count,
                    'url' => $context->url("/projects/{$project->uid}"),
                ])->values()->all(),
            'url' => $context->url('/projects'),
        ];
    }
}
