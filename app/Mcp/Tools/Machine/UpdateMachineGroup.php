<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\AuditContext;
use App\Support\Tags\Tags;

final class UpdateMachineGroup extends Tool
{
    public function name(): string
    {
        return 'update_machine_group';
    }

    public function title(): string
    {
        return 'Change a machine group';
    }

    public function description(): string
    {
        return MachineGroups::DEPRECATED.'Renames a tag and/or changes which machines have it. machines replaces the whole membership (an empty list empties it); add and remove change it a few at a time (applied after machines, if both are given). policy gives that policy a rule for the tag (or "default" takes the rules off). Leave out what shouldn’t change. A machine can have many tags, so nothing moves out of another group.';
    }

    public function inputSchema(): array
    {
        $machine = Schema::machine('A machine: its id or name.');

        return Schema::object([
            'group' => Schema::string('The group: its id or name (the tag’s).', maxLength: 120),
            'name' => Schema::string('A new name for it (up to 60 characters).', maxLength: 60),
            'machines' => Schema::array($machine, 'Exactly the machines it should have.', 500),
            'add' => Schema::array($machine, 'Machines to put in it.', 500),
            'remove' => Schema::array($machine, 'Machines to take out of it.', 500),
            'policy' => Schema::string('The machine policy its machines follow (unless one picked its own): an id or name from list_machine_policies, or "default" to follow the workspace’s default.', maxLength: 60),
        ], ['group']);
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
        $data = $this->validate(ServerWork::trimmed($arguments, 'name'), [
            'group' => ['required', ServerWork::reference()],
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'machines' => ['sometimes', 'array', 'list', 'max:500'],
            'machines.*' => [ServerWork::reference()],
            'add' => ['sometimes', 'array', 'list', 'max:500'],
            'add.*' => [ServerWork::reference()],
            'remove' => ['sometimes', 'array', 'list', 'max:500'],
            'remove.*' => [ServerWork::reference()],
            'policy' => ['sometimes', 'nullable'],
        ]);
        if (! isset($data['name']) && ! isset($data['machines']) && ! isset($data['add']) && ! isset($data['remove']) && ! array_key_exists('policy', $data)) {
            throw new ToolError('Give a new name, machines, add, remove or policy: there’s nothing to change.');
        }

        $tag = MachineGroups::find($context, $data['group']);
        $current = $tag->machines()->pluck('machines.id')->map(fn ($id) => (int) $id)->all();
        $ids = isset($data['machines']) ? MachineGroups::machines($context, $data['machines'])->pluck('id')->all() : $current;
        $added = MachineGroups::machines($context, $data['add'] ?? [])->pluck('id')->all();
        $removed = MachineGroups::machines($context, $data['remove'] ?? [])->pluck('id')->all();
        $ids = array_values(array_diff(array_unique([...$ids, ...$added]), $removed));

        $before = $tag->name;
        $renamed = isset($data['name']) && Tags::update($tag, ['name' => $data['name']]) !== [];
        $policyBefore = MachineGroups::policyOf($tag)?->id;
        $policy = array_key_exists('policy', $data) ? MachineGroups::policy($context, $data['policy']) : false;
        MachineGroups::save($context, $tag, $ids, $policy);

        $sorted = fn (array $list): array => collect($list)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $regrouped = $sorted($current) !== $sorted($ids);
        $repolicied = $policy !== false && $policy !== $policyBefore;
        if ($renamed) {
            $context->record('tag.update', $tag->name, meta: ['from' => $before]);
        }
        if ($regrouped) {
            $context->record('tags.assign', null, meta: ['type' => 'machine', 'count' => count(array_merge(array_diff($current, $ids), array_diff($ids, $current)))]);
        }
        if (! $renamed && ! $regrouped && ! $repolicied) {
            AuditContext::nothingChanged();
        }

        return [
            'group' => MachineGroups::present($tag->refresh(), $context),
            'moved' => [],
            'removed' => count(array_diff($current, $ids)),
            'deprecated' => 'Machine groups are tags now. Use update_tag, tag_resources and untag_resources.',
        ];
    }
}
