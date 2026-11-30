<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\Tools\Machine\ServerWork;
use App\Support\Tags\Tags;

final class DeleteTag extends Tool
{
    public function name(): string
    {
        return 'delete_tag';
    }

    public function title(): string
    {
        return 'Delete a tag';
    }

    public function description(): string
    {
        return 'Deletes a tag. The machines and projects it was on stay as they are without it; policy rules and status pages that followed it stop following it, so machines can move to another policy. Ask the person before deleting, then pass confirm set to the tag’s name exactly.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'tag' => TagRefs::schema(),
            'confirm' => Schema::confirm('the tag’s name'),
        ], ['tag', 'confirm']);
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
        $data = $this->validate($arguments, [
            'tag' => ['required'],
            'confirm' => ['nullable', 'string', 'max:200'],
        ]);
        $tag = TagRefs::find($context, $data['tag']);
        ServerWork::confirm($data, $tag->name, 'tag');

        $present = TagRefs::present($tag, $context);
        Tags::delete($tag);
        $context->record('tag.delete', $tag->name);

        return ['deleted' => $present];
    }
}
