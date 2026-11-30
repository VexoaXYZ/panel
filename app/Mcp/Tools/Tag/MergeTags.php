<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Tags\Tags;

final class MergeTags extends Tool
{
    public function name(): string
    {
        return 'merge_tags';
    }

    public function title(): string
    {
        return 'Merge two tags';
    }

    public function description(): string
    {
        return 'Folds one tag into another: everything tagged with `tag` gets `into`, policy rules and status pages that followed `tag` follow `into`, and `tag` is deleted. Useful for duplicates like prod and production.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'tag' => TagRefs::schema('The tag to fold in and delete: its id or name.'),
            'into' => TagRefs::schema('The tag that stays: its id or name.'),
        ], ['tag', 'into']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['tag' => ['required'], 'into' => ['required']]);
        $from = TagRefs::find($context, $data['tag']);
        $into = TagRefs::find($context, $data['into']);

        Tags::merge($from, $into);
        $context->record('tag.merge', $into->name, meta: ['from' => $from->name]);

        return ['merged' => $from->name, 'tag' => TagRefs::present($into->refresh(), $context)];
    }
}
