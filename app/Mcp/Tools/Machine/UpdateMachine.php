<?php

namespace App\Mcp\Tools\Machine;

use App\Enums\MachineEnvironment;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\AuditContext;
use App\Support\Machines\MachineMetadata;
use App\Support\Machines\MachineName;
use App\Support\Machines\MachinePolicies;
use App\Support\Tags\Tags;
use Illuminate\Validation\Rule;

final class UpdateMachine extends Tool
{
    public function name(): string
    {
        return 'update_machine';
    }

    public function title(): string
    {
        return 'Rename a machine or change its environment';
    }

    public function description(): string
    {
        return 'Renames a machine, changes its environment (production, staging or development) and/or the machine policy it follows, like its settings page. What you leave out stays as it is. A name or environment only changes how ServerOS shows the machine (its hostname stays). A policy (an id or name from list_machine_policies, or "inherit" to follow the first policy whose rules match it, else the workspace’s default) is sent to the machine’s daemon: what it discovers, whether it sends logs and how IPs are masked, and how it updates. tags sets exactly its tags; add_tags and remove_tags change them a few at a time (policies with tag rules follow at once). Returns the machine and what changed; each change is noted in the activity log.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'name' => Schema::string('The new name (up to 255 characters).', maxLength: 255),
            'environment' => Schema::string('The new environment.', array_map(fn (MachineEnvironment $e) => $e->value, MachineEnvironment::cases())),
            'policy' => Schema::string('The machine policy it follows: an id or name from list_machine_policies, or "inherit" to follow the first policy whose rules match it, else the default.', maxLength: 60),
            'provider' => Schema::string('Its provider. Empty: back to what detection says.', maxLength: 60),
            'region' => Schema::string('Its region. Empty: back to what detection says.', maxLength: 60),
            'tier' => Schema::string('Its tier. Empty: none.', maxLength: 60),
            'tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Exactly the tags it should have (names that aren’t tags yet are made; an empty list takes them all off).', 30),
            'add_tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Tags to put on it; a scoped tag (team:infra) takes the place of one in the same scope.', 30),
            'remove_tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Tags to take off it.', 30),
            'labels' => ['type' => 'object', 'description' => 'Deprecated, use add_tags: {"customer": "acme"} puts the tag customer:acme on it; a null or empty value takes any customer: tag off.', 'additionalProperties' => ['type' => ['string', 'null']]],
        ], ['machine']);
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
            'machine' => ['required', ServerWork::reference()],
            'name' => ['sometimes', 'required', 'string', 'max:255', MachineName::rule()],
            'environment' => ['sometimes', 'required', Rule::enum(MachineEnvironment::class)],
            'policy' => ['sometimes', 'required'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:60'],
            'region' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tier' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tags' => ['sometimes', 'array', 'list', 'max:30'],
            'add_tags' => ['sometimes', 'array', 'list', 'max:30'],
            'remove_tags' => ['sometimes', 'array', 'list', 'max:30'],
            'labels' => ['sometimes', 'array'],
        ]);
        $metadata = array_intersect_key($data, array_flip(['provider', 'region', 'tier']));
        $tagging = array_intersect_key($data, array_flip(['tags', 'add_tags', 'remove_tags', 'labels'])) !== [];
        if (! isset($data['name']) && ! isset($data['environment']) && ! isset($data['policy']) && $metadata === [] && ! $tagging) {
            throw new ToolError('Give a new name, environment, policy, details or tags.');
        }

        $machine = $context->machine($data['machine']);
        $workspace = $context->workspace;
        $set = array_key_exists('tags', $data) ? Tags::resolve($workspace, $data['tags'], create: true) : null;
        $add = Tags::resolve($workspace, $data['add_tags'] ?? [], create: true);
        $remove = Tags::resolve($workspace, $data['remove_tags'] ?? []);
        foreach ($data['labels'] ?? [] as $key => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $add->push(Tags::findOrCreate($workspace, trim((string) $key).':'.$value));
            } else {
                $machine->loadMissing('tags');
                $remove = $remove->merge($machine->tags->filter(fn ($tag) => mb_strtolower((string) $tag->scope()) === mb_strtolower(trim((string) $key))));
            }
        }
        $policyBefore = isset($data['policy']) ? MachinePolicies::for($machine) : null;
        if (isset($data['policy'])) {
            $machine->forceFill(['machine_policy_id' => mb_strtolower(trim((string) $data['policy'])) === 'inherit' ? null : MachinePolicyRefs::find($context, $data['policy'])->id]);
        }
        $machine->forceFill([
            'name' => isset($data['name']) ? trim($data['name']) : $machine->name,
            'environment' => isset($data['environment']) ? MachineEnvironment::from($data['environment']) : $machine->environment,
        ]);

        $changed = [];
        if ($machine->isDirty('name')) {
            $changed['name'] = ['from' => $machine->getOriginal('name'), 'to' => $machine->name];
            $context->record('machine.rename', $machine->name, $machine, ['from' => $machine->getOriginal('name')]);
        }
        if ($machine->isDirty('environment')) {
            $changed['environment'] = ['from' => $machine->getOriginal('environment')?->value, 'to' => $machine->environment->value];
            $context->record('machine.environment', $machine->name, $machine, ['to' => $machine->environment->value]);
        }
        $policyBefore ??= $metadata === [] && ! $tagging ? null : MachinePolicies::for($machine);
        $fields = MachineMetadata::apply($machine, $metadata);
        if ($fields !== []) {
            $changed['details'] = $fields;
            $context->record('machine.metadata', $machine->name, $machine, ['fields' => $fields]);
        }
        $machine->save();
        if ($tagging) {
            $before = $machine->tags()->pluck('name')->all();
            if (Tags::change($workspace, 'machine', [$machine->id], $set, $add, $remove) > 0) {
                $machine->unsetRelation('tags');
                $changed['tags'] = ['from' => $before, 'to' => $machine->tags()->pluck('name')->all()];
                $fields[] = 'tags';
                $context->record('tags.assign', null, meta: ['type' => 'machine', 'count' => 1]);
            }
        }
        if ($policyBefore !== null && ($machine->wasChanged('machine_policy_id') || $fields !== [])) {
            $machine->unsetRelation('policy');
            $policyAfter = MachinePolicies::for($machine);
            if ($machine->wasChanged('machine_policy_id') || $policyAfter->id !== $policyBefore->id) {
                $changed['policy'] = ['from' => $policyBefore->name, 'to' => $policyAfter->name];
                $context->record('machine.policy', $machine->name, $machine, ['from' => $policyBefore->name, 'to' => $policyAfter->name]);
            }
            if ($policyAfter->id !== $policyBefore->id) {
                $changed['policy']['sentToMachine'] = MachinePolicies::sync($machine);
            }
        }
        if ($changed === []) {
            AuditContext::nothingChanged();
        }

        return [
            'changed' => $changed === [] ? null : $changed,
            'note' => $changed === [] ? 'Nothing to change: it already had that name, environment and policy.' : null,
            'machine' => MachineView::row($machine->unsetRelation('tags'), $context),
        ];
    }
}
