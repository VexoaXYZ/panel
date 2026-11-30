<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Audit\AuditContext;
use App\Support\Tags\Tags;
use Illuminate\Support\Facades\DB;

final class TagResources extends Tool
{
    public function name(): string
    {
        return 'tag_resources';
    }

    public function title(): string
    {
        return 'Tag machines or projects';
    }

    public function description(): string
    {
        return 'Puts tags on machines or projects (type machine or project; resources by id or name). Tags are given by id or name; names that aren’t tags yet are made. A scoped tag (team:infra) takes the place of one in the same scope (team:web). With replace true, the tags given are exactly what each one ends up with (an empty list takes every tag off). Machine policies with tag rules follow the change at once.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'type' => Schema::string('What to tag.', array_keys(Tags::TYPES)),
            'resources' => Schema::array(Schema::string('A machine or project: its id or name.', maxLength: 255), 'The machines or projects.', 500),
            'tags' => Schema::array(TagRefs::schema('A tag: its id or name.'), 'The tags.', Tags::MAX_PER_RESOURCE),
            'replace' => Schema::boolean('true: these are exactly the tags each one has; others come off.'),
        ], ['type', 'resources', 'tags']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'type' => ['required', 'in:'.implode(',', array_keys(Tags::TYPES))],
            'resources' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'tags' => ['present', 'array', 'list', 'max:'.Tags::MAX_PER_RESOURCE],
            'replace' => ['sometimes', 'boolean'],
        ]);
        /** @var 'machine'|'project' $type */
        $type = $data['type'];
        $ids = TagRefs::resources($context, $type, $data['resources']);
        $replace = (bool) ($data['replace'] ?? false);
        [$tags, $changed] = DB::transaction(function () use ($context, $type, $ids, $data, $replace) {
            $tags = Tags::resolve($context->workspace, $data['tags'], create: true);

            return [$tags, $replace
                ? Tags::change($context->workspace, $type, $ids, set: $tags)
                : Tags::change($context->workspace, $type, $ids, add: $tags)];
        });
        if ($changed === 0) {
            AuditContext::nothingChanged();
        } else {
            $context->record('tags.assign', null, meta: ['type' => $type, 'count' => $changed, 'added' => $tags->pluck('name')->implode(', ')]);
        }

        return ['changed' => $changed, 'tags' => $tags->map(fn ($tag) => TagRefs::present($tag, $context))->values()->all()];
    }
}
