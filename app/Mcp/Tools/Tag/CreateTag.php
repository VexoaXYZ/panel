<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Tags\Tags;

final class CreateTag extends Tool
{
    public function name(): string
    {
        return 'create_tag';
    }

    public function title(): string
    {
        return 'Create a tag';
    }

    public function description(): string
    {
        return 'Creates a tag. A name (up to '.Tags::MAX_NAME.' characters, no commas; unique in the workspace, any case), an optional color ('.implode(', ', Tags::COLORS).'; one is picked from the name without it) and an optional description. A name with a colon, like team:infra, is scoped: a machine or project has one tag per scope at most. Use tag_resources to put it on machines or projects; it also makes tags that don’t exist yet.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'name' => Schema::string('The tag’s name.', maxLength: Tags::MAX_NAME),
            'color' => Schema::string('Its color.', Tags::COLORS),
            'description' => Schema::string('What it’s for (up to '.Tags::MAX_DESCRIPTION.' characters).', maxLength: Tags::MAX_DESCRIPTION),
        ], ['name']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'name' => ['required', 'string', 'max:'.Tags::MAX_NAME],
            'color' => ['sometimes', 'nullable', 'in:'.implode(',', Tags::COLORS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Tags::MAX_DESCRIPTION],
        ]);

        $tag = Tags::create($context->workspace, $data['name'], $data['color'] ?? null, $data['description'] ?? null);
        $context->record('tag.create', $tag->name);

        return ['tag' => TagRefs::present($tag, $context)];
    }
}
