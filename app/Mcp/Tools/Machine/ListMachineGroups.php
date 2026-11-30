<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\Tag;

final class ListMachineGroups extends Tool
{
    public function name(): string
    {
        return 'list_machine_groups';
    }

    public function title(): string
    {
        return 'List machine groups';
    }

    public function description(): string
    {
        return MachineGroups::DEPRECATED.'Lists the workspace’s tags that are on machines, as groups: each with its id, name, the policy its machines follow and its machines (id, name, environment, status), and how many machines have no tag.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $tags = $context->workspace->tags()->whereHas('machines')->get();

        return [
            'groups' => $tags->map(fn (Tag $tag) => MachineGroups::present($tag, $context))->all(),
            'ungroupedMachines' => $context->workspace->machines()->whereDoesntHave('tags')->count(),
            'url' => $context->url('/settings/tags'),
            'deprecated' => 'Machine groups are tags now. Use list_tags.',
        ];
    }
}
