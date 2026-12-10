<?php

namespace App\Support\Workflows;

use App\Mcp\McpContext;
use App\Models\Activity;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Support\Agents\AgentTasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Runs an AI agent started: who it was, why, and the person who approved it.
 * An agent never acts on a machine directly; it asks for a workflow a person
 * allowed (AgentAccess), and an "ask" workflow's run waits here for approval.
 *
 * A run's agent: {kind: mcp|api|assistant|fixes, name, reason, token?, fix?,
 * approval: {state: pending|approved|declined|expired, by?, byName?, at?, why?}}
 */
class AgentRuns
{
    public const APPROVAL_HOURS = 24;

    public const STATE = 'approval';

    public function __construct(private readonly WorkflowEngine $engine) {}

    /** @return array<string, mixed> */
    public static function fromMcp(McpContext $context, ?string $reason, bool $ask): array
    {
        return array_filter([
            'kind' => match ($context->via) {
                'assistant' => 'assistant',
                'api' => 'api',
                default => 'mcp',
            },
            'name' => $context->client(),
            'token' => $context->token?->id,
            'reason' => self::reason($reason),
            'approval' => $ask ? ['state' => 'pending'] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The agent behind a run, counting a coding-agent task's own runs.
     *
     * @return array<string, mixed>|null
     */
    public static function of(WorkflowRun $run): ?array
    {
        if (is_array($run->agent)) {
            return $run->agent;
        }
        if (($run->trigger['kind'] ?? null) === AgentTasks::TRIGGER) {
            return ['kind' => 'task', 'name' => 'Coding agent', 'task' => $run->trigger['data']['task'] ?? null];
        }

        return null;
    }

    /**
     * What the activity log keeps of an agent: which one, and who approved it.
     *
     * @param  array<string, mixed>|null  $agent
     * @return array<string, mixed>
     */
    public static function meta(?array $agent): array
    {
        if ($agent === null) {
            return [];
        }

        return array_filter([
            'agent' => $agent['kind'] ?? null,
            'agent_name' => $agent['name'] ?? null,
            'token' => $agent['token'] ?? null,
            'fix' => $agent['fix'] ?? null,
            'task' => $agent['task'] ?? null,
            'approved_by' => ($agent['approval']['state'] ?? null) === 'approved' ? ($agent['approval']['byName'] ?? null) : null,
        ], fn ($v) => $v !== null);
    }

    public static function reason(?string $reason): ?string
    {
        $reason = trim((string) $reason);

        return $reason === '' ? null : mb_substr($reason, 0, 500);
    }

    public static function expiresAt(WorkflowRun $run): ?CarbonImmutable
    {
        return $run->state === self::STATE ? $run->started_at->addHours(self::APPROVAL_HOURS) : null;
    }

    /**
     * What a page shows of a run's agent.
     *
     * @return array<string, mixed>|null
     */
    public static function props(WorkflowRun $run): ?array
    {
        $agent = self::of($run);
        if ($agent === null) {
            return null;
        }
        $approval = is_array($agent['approval'] ?? null) ? $agent['approval'] : null;

        return [
            'kind' => (string) ($agent['kind'] ?? 'mcp'),
            'name' => (string) ($agent['name'] ?? 'An agent'),
            'reason' => $agent['reason'] ?? null,
            'approval' => $approval === null ? null : [
                'state' => (string) ($approval['state'] ?? 'pending'),
                'by' => $approval['byName'] ?? null,
                'at' => $approval['at'] ?? null,
                'why' => $approval['why'] ?? null,
            ],
            'expiresAt' => self::expiresAt($run)?->toIso8601String(),
            'steps' => self::plannedSteps($run),
        ];
    }

    /**
     * The steps a run may take, in order from its trigger, as a person reads them.
     *
     * @return list<array{id: string, kind: string, title: string, destructive: bool}>
     */
    public static function plannedSteps(WorkflowRun $run): array
    {
        return self::stepsOf($run->graph);
    }

    /**
     * @param  array{nodes?: list<array<string, mixed>>, edges?: list<array<string, mixed>>}  $graph
     * @return list<array{id: string, kind: string, title: string, destructive: bool}>
     */
    public static function stepsOf(array $graph): array
    {
        $nodes = collect($graph['nodes'] ?? [])->keyBy('id');
        $edges = collect($graph['edges'] ?? []);
        $trigger = $nodes->firstWhere('kind', 'trigger');
        $seen = [];
        $queue = $trigger === null ? [] : [(string) $trigger['id']];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($edges->where('source', $id)->pluck('target') as $target) {
                $queue[] = (string) $target;
            }
        }

        $out = [];
        foreach (array_keys($seen) as $id) {
            $node = $nodes->get($id);
            if ($node === null || $node['kind'] === 'trigger') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'kind' => (string) $node['kind'],
                'title' => ($node['title'] ?? '') !== '' ? (string) $node['title'] : WorkflowText::kindLabel((string) $node['kind']),
                'destructive' => AgentAccess::destructive((string) $node['kind']),
            ];
        }

        return $out;
    }

    /** @throws RuntimeException */
    public function approve(WorkflowRun $run, User $user): void
    {
        DB::transaction(function () use ($run, $user) {
            $this->lockWaiting($run);
            $agent = $run->agent ?? [];
            $agent['approval'] = ['state' => 'approved', 'by' => $user->id, 'byName' => $user->name, 'at' => now()->toIso8601String()];
            $run->forceFill(['state' => 'running', 'agent' => $agent, 'started_at' => now()]);
            $this->engine->log($run, null, 'info', "Approved by {$user->name}.");
            $run->save();
            Activity::record($run->workflow->workspace_id, 'workflow.approve', $run->workflow->name, null, $user, ['run' => $run->id, ...self::meta($agent)]);
        });

        $this->engine->advance($run);
    }

    /** @throws RuntimeException */
    public function decline(WorkflowRun $run, User $user, ?string $why): void
    {
        DB::transaction(function () use ($run, $user, $why) {
            $this->lockWaiting($run);
            $why = self::reason($why);
            $agent = $run->agent ?? [];
            $agent['approval'] = array_filter(['state' => 'declined', 'by' => $user->id, 'byName' => $user->name, 'at' => now()->toIso8601String(), 'why' => $why], fn ($v) => $v !== null);
            $run->forceFill(['state' => 'cancelled', 'agent' => $agent, 'finished_at' => now()]);
            $this->engine->log($run, null, 'warning', "Declined by {$user->name}".($why !== null ? ": {$why}" : '.'));
            $run->save();
            Activity::record($run->workflow->workspace_id, 'workflow.decline', $run->workflow->name, null, $user, array_filter(['run' => $run->id, 'why' => $why, ...self::meta($agent)], fn ($v) => $v !== null));
        });
    }

    /** Ends requests nobody answered in time. */
    public function expire(): int
    {
        $expired = 0;
        WorkflowRun::query()
            ->where('state', self::STATE)
            ->where('started_at', '<', now()->subHours(self::APPROVAL_HOURS))
            ->limit(200)
            ->get()
            ->each(function (WorkflowRun $run) use (&$expired) {
                $done = DB::transaction(function () use ($run) {
                    $locked = WorkflowRun::query()->lockForUpdate()->find($run->id);
                    if ($locked === null || $locked->state !== self::STATE) {
                        return false;
                    }
                    $run->setRawAttributes($locked->getAttributes(), true);
                    $agent = $run->agent ?? [];
                    $agent['approval'] = ['state' => 'expired', 'at' => now()->toIso8601String()];
                    $run->forceFill(['state' => 'cancelled', 'agent' => $agent, 'finished_at' => now()]);
                    $this->engine->log($run, null, 'warning', 'Nobody approved it within '.self::APPROVAL_HOURS.' hours, so it didn’t run.');
                    $run->save();
                    Activity::system($run->workflow->workspace_id, 'workflow.expire', $run->workflow->name, null, ['run' => $run->id, ...self::meta($agent)]);

                    return true;
                });
                $expired += $done ? 1 : 0;
            });

        return $expired;
    }

    private function lockWaiting(WorkflowRun $run): void
    {
        $locked = WorkflowRun::query()->lockForUpdate()->find($run->id);
        if ($locked === null || $locked->state !== self::STATE) {
            throw new RuntimeException('This run isn’t waiting for approval any more.');
        }
        $run->setRawAttributes($locked->getAttributes(), true);
        if ($run->started_at->lt(now()->subHours(self::APPROVAL_HOURS))) {
            throw new RuntimeException('This request expired: nobody approved it within '.self::APPROVAL_HOURS.' hours.');
        }
    }
}
