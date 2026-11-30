<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Models\Machine;
use App\Support\Tags\Tags;

final class CreateMachineGroup extends Tool
{
    public function name(): string
    {
        return 'create_machine_group';
    }

    public function title(): string
    {
        return 'Create a machine group';
    }

    public function description(): string
    {
        return MachineGroups::DEPRECATED.'Creates a tag with this name and puts it on the machines given (ids or names; may be empty). Give policy (a machine policy’s id or name) to give that policy a rule for the tag, so its machines follow it unless one picked its own. Returns the group with its id, which is the tag’s id.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'name' => Schema::string('The group’s name.', maxLength: 60),
            'machines' => Schema::array(Schema::machine('A machine: its id or name.'), 'The machines to put in it.', 500),
            'policy' => Schema::string('The machine policy its machines follow: an id or name from list_machine_policies. Leave it out for the workspace’s default.', maxLength: 60),
        ], ['name']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate(ServerWork::trimmed($arguments, 'name'), [
            'name' => ['required', 'string', 'max:60'],
            'machines' => ['sometimes', 'array', 'list', 'max:500'],
            'machines.*' => [ServerWork::reference()],
            'policy' => ['sometimes', 'nullable'],
        ]);

        $machines = MachineGroups::machines($context, $data['machines'] ?? []);
        $tag = Tags::create($context->workspace, $data['name']);
        $policy = MachineGroups::policy($context, $data['policy'] ?? null);
        MachineGroups::save($context, $tag, array_values($machines->map(fn (Machine $m) => $m->id)->all()), $policy);
        $context->record('tag.create', $tag->name);

        return [
            'group' => MachineGroups::present($tag, $context),
            'moved' => [],
            'deprecated' => 'Machine groups are tags now. Use create_tag and tag_resources.',
        ];
    }
}
