<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\AuditContext;
use App\Support\Tags\Tags;

final class UpdateTag extends Tool
{
    public function name(): string
    {
        return 'update_tag';
    }

    public function title(): string
    {
        return 'Change a tag';
    }

    public function description(): string
    {
        return 'Renames a tag and/or changes its color or description. Leave out what shouldn’t change; an empty description clears it. Everything tagged keeps the tag, and policy rules and status pages that follow it keep following it. To fold one tag into another, use merge_tags.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'tag' => TagRefs::schema(),
            'name' => Schema::string('A new name.', maxLength: Tags::MAX_NAME),
            'color' => Schema::string('A new color.', Tags::COLORS),
            'description' => Schema::string('A new description; empty to clear it.', maxLength: Tags::MAX_DESCRIPTION),
        ], ['tag']);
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
            'tag' => ['required'],
            'name' => ['sometimes', 'required', 'string', 'max:'.Tags::MAX_NAME],
            'color' => ['sometimes', 'required', 'in:'.implode(',', Tags::COLORS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Tags::MAX_DESCRIPTION],
        ]);
        $changes = array_intersect_key($data, array_flip(['name', 'color', 'description']));
        if ($changes === []) {
            throw new ToolError('Give a new name, color or description: there’s nothing to change.');
        }

        $tag = TagRefs::find($context, $data['tag']);
        $before = $tag->name;
        $fields = Tags::update($tag, $changes);
        if ($fields === []) {
            AuditContext::nothingChanged();
        } else {
            $context->record('tag.update', $tag->name, meta: array_filter(['from' => $before !== $tag->name ? $before : null, 'fields' => implode(', ', $fields)]));
        }

        return ['tag' => TagRefs::present($tag, $context), 'changed' => $fields];
    }
}
