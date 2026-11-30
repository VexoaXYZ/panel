<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Audit\AuditContext;
use App\Support\Tags\Tags;

final class UntagResources extends Tool
{
    public function name(): string
    {
        return 'untag_resources';
    }

    public function title(): string
    {
        return 'Take tags off machines or projects';
    }

    public function description(): string
    {
        return 'Takes tags off machines or projects (type machine or project; resources and tags by id or name). The tags themselves stay; delete_tag removes one everywhere.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'type' => Schema::string('What to untag.', array_keys(Tags::TYPES)),
            'resources' => Schema::array(Schema::string('A machine or project: its id or name.', maxLength: 255), 'The machines or projects.', 500),
            'tags' => Schema::array(TagRefs::schema('A tag: its id or name.'), 'The tags to take off.', 100),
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
            'tags' => ['required', 'array', 'list', 'min:1', 'max:100'],
        ]);
        /** @var 'machine'|'project' $type */
        $type = $data['type'];
        $ids = TagRefs::resources($context, $type, $data['resources']);
        $tags = Tags::resolve($context->workspace, $data['tags']);

        $changed = Tags::change($context->workspace, $type, $ids, remove: $tags);
        if ($changed === 0) {
            AuditContext::nothingChanged();
        } else {
            $context->record('tags.assign', null, meta: ['type' => $type, 'count' => $changed, 'removed' => $tags->pluck('name')->implode(', ')]);
        }

        return ['changed' => $changed];
    }
}
