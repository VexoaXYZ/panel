<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Present;
use App\Mcp\ToolError;
use App\Models\Machine;
use App\Models\MachinePolicy;
use App\Models\Tag;
use App\Support\Machines\MachinePolicies;
use App\Support\Tags\Tags;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Machine groups are tags now. The *_machine_group tools stay for one
 * release and work on tags: a group is a tag, its machines are the machines
 * with that tag, and its policy is the policy with a rule for that tag.
 */
final class MachineGroups
{
    public const DEPRECATED = 'Deprecated: machine groups are tags now, use the tag tools (list_tags, tag_resources). ';

    public static function find(McpContext $context, mixed $reference): Tag
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            throw new ToolError('Say which group: its id or name. list_tags shows them.');
        }

        return Tags::find($context->workspace, $reference)
            ?? throw new ToolError("No machine group “{$reference}” in {$context->workspace->name}. Groups are tags now: list_tags shows them.");
    }

    /**
     * @param  list<mixed>  $references
     * @return Collection<int, Machine>
     */
    public static function machines(McpContext $context, array $references): Collection
    {
        return collect($references)->map(fn ($reference) => $context->machine($reference))->unique('id')->values();
    }

    /**
     * Gives the tag exactly these machines, and (unless $policyId is false)
     * makes the policy with that id the one its machines follow.
     *
     * @param  list<int>  $machineIds
     */
    public static function save(McpContext $context, Tag $tag, array $machineIds, int|null|false $policyId = false): void
    {
        $workspace = $context->workspace;
        $members = $tag->machines()->pluck('machines.id')->map(fn ($id) => (int) $id)->all();
        $leaving = array_values(array_diff($members, $machineIds));
        $joining = array_values(array_diff($machineIds, $members));

        MachinePolicies::whileChanging($workspace, [...$members, ...$machineIds], fn () => DB::transaction(function () use ($workspace, $tag, $leaving, $joining, $policyId) {
            if ($leaving !== []) {
                Tags::change($workspace, 'machine', $leaving, remove: collect([$tag]));
            }
            if ($joining !== []) {
                Tags::change($workspace, 'machine', $joining, add: collect([$tag]));
            }
            if ($policyId !== false) {
                self::setPolicy($workspace->machinePolicies()->get(), $tag, $policyId);
            }
        }));
    }

    public static function policy(McpContext $context, mixed $reference): ?int
    {
        if ($reference === null || mb_strtolower(trim((string) $reference)) === 'default') {
            return null;
        }

        return MachinePolicyRefs::find($context, $reference)->id;
    }

    /** The policy with a rule for this tag, if one has it. */
    public static function policyOf(Tag $tag): ?MachinePolicy
    {
        return MachinePolicies::ruled($tag->workspace_id)
            ->first(fn (MachinePolicy $policy) => collect($policy->applies_to ?? [])->contains(fn (array $rule) => $rule['field'] === 'tag' && (int) $rule['value'] === $tag->id));
    }

    /** @return array<string, mixed> */
    public static function present(Tag $tag, McpContext $context): array
    {
        $machines = $tag->machines()->orderBy('name')->get();

        return [
            'id' => $tag->id,
            'name' => $tag->name,
            'policy' => self::policyOf($tag)->name ?? 'default',
            'machineCount' => $machines->count(),
            'machines' => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
                'environment' => $machine->environment->value,
                'status' => Present::connection($machine),
            ])->all(),
        ];
    }

    /** @param  Collection<int, MachinePolicy>  $policies */
    private static function setPolicy(Collection $policies, Tag $tag, ?int $policyId): void
    {
        $rule = ['field' => 'tag', 'value' => (string) $tag->id];
        foreach ($policies as $policy) {
            $rules = array_values(array_filter($policy->applies_to ?? [], fn (array $r) => ! ($r['field'] === 'tag' && (int) $r['value'] === $tag->id)));
            if ($policy->id === $policyId && ! $policy->is_default) {
                $rules[] = $rule;
            }
            if ($rules !== ($policy->applies_to ?? [])) {
                $policy->forceFill(['applies_to' => $rules === [] ? null : $rules])->save();
            }
        }
    }
}
