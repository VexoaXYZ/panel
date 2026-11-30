<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Tags\Tags;

final class DeleteMachineGroup extends Tool
{
    public function name(): string
    {
        return 'delete_machine_group';
    }

    public function title(): string
    {
        return 'Delete a machine group';
    }

    public function description(): string
    {
        return MachineGroups::DEPRECATED.'Deletes the tag. Its machines and projects stay, without it; nothing on the machines changes. Ask the person before deleting, then pass confirm set to the group’s name exactly.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'group' => Schema::string('The group: its id or name (the tag’s).', maxLength: 120),
            'confirm' => Schema::confirm('the group’s name'),
        ], ['group', 'confirm']);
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
            'group' => ['required', ServerWork::reference()],
            'confirm' => ['nullable', 'string', 'max:200'],
        ]);
        $tag = MachineGroups::find($context, $data['group']);
        ServerWork::confirm($data, $tag->name, 'group');

        $machines = $tag->machines()->count();
        Tags::delete($tag);
        $context->record('tag.delete', $tag->name);

        return [
            'deleted' => ['id' => $tag->id, 'name' => $tag->name],
            'machinesUngrouped' => $machines,
            'deprecated' => 'Machine groups are tags now. Use delete_tag.',
        ];
    }
}
