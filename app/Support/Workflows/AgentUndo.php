<?php

namespace App\Support\Workflows;

use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Support\Backups\BackupRunner;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppVersions;
use RuntimeException;

/**
 * Undo for what an agent's run did, only where going back is well defined:
 * a stop starts again, a start stops again, a release or redeploy goes back
 * to the version before it, and a step that had a snapshot taken first can
 * put that snapshot back.
 */
class AgentUndo
{
    public const KINDS = ['start', 'stop', 'rollback', 'redeploy', 'restore'];

    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly BackupRunner $backups,
        private readonly AppVersions $versions,
    ) {}

    /**
     * What can be undone, step by step.
     *
     * @return list<array{node: string, title: string, kind: string, commit?: string}>
     */
    public static function options(WorkflowRun $run): array
    {
        if (! is_array($run->agent) || $run->state === AgentRuns::STATE) {
            return [];
        }

        $out = [];
        foreach ($run->graph['nodes'] ?? [] as $node) {
            $id = (string) $node['id'];
            $step = $run->steps[$id] ?? null;
            if (! is_array($step)) {
                continue;
            }
            $title = ($node['title'] ?? '') !== '' ? (string) $node['title'] : WorkflowText::kindLabel((string) $node['kind']);
            foreach (self::forStep($run, $node, $step) as $option) {
                if (! in_array($option['kind'], $step['undone'] ?? [], true)) {
                    $out[] = ['node' => $id, 'title' => $title, ...$option];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $step
     * @return list<array{kind: string, commit?: string}>
     */
    private static function forStep(WorkflowRun $run, array $node, array $step): array
    {
        $options = [];
        $did = ($step['state'] ?? null) === 'succeeded';
        if ($did && in_array($node['kind'], ['stop', 'start'], true)) {
            $options[] = ['kind' => $node['kind'] === 'stop' ? 'start' : 'stop'];
        }
        if ($did && $node['kind'] === 'release' && is_string($step['rollbackTo'] ?? null) && ! ($step['rolledBack'] ?? false)) {
            $options[] = ['kind' => 'rollback', 'commit' => substr($step['rollbackTo'], 0, 7)];
        }
        if ($did && $node['kind'] === 'redeploy' && ($before = self::redeployedFrom($run, $step)) !== null) {
            $options[] = ['kind' => 'redeploy', 'commit' => substr($before, 0, 7)];
        }
        // A snapshot is the data as it was before the step, whatever the step did after.
        if (is_int($step['snapshot'] ?? null) && in_array($step['state'] ?? null, ['succeeded', 'failed'], true)) {
            $options[] = ['kind' => 'restore'];
        }

        return $options;
    }

    /** @param  array<string, mixed>  $step */
    private static function redeployedFrom(WorkflowRun $run, array $step): ?string
    {
        $before = is_string($step['app'] ?? null) ? ($step['before'] ?? null) : null;
        $job = DaemonJob::query()->find((string) (($step['jobs'] ?? [])[0] ?? ''));
        $after = $job?->command['job']['commit'] ?? null;

        return is_string($before) && is_string($after) && $before !== $after ? $before : null;
    }

    /** @throws RuntimeException */
    public function undo(WorkflowRun $run, string $nodeId, string $kind, User $user): DaemonJob
    {
        $option = collect(self::options($run))->first(fn (array $o) => $o['node'] === $nodeId && $o['kind'] === $kind);
        $node = collect($run->graph['nodes'] ?? [])->firstWhere('id', $nodeId);
        if ($option === null || ! is_array($node)) {
            throw new RuntimeException('That can’t be undone, or it was undone already.');
        }
        $step = $run->steps[$nodeId];
        $rules = (array) ($node['rules'] ?? []);
        $workspace = $run->workflow->workspace;

        $job = match ($kind) {
            'start', 'stop' => $this->serviceAction($run, $rules, $kind, $user),
            'rollback' => $this->release($run, $rules, (string) $step['rollbackTo'], $user),
            'redeploy' => $this->versions->rollback($this->machine($run, $rules), $user, (string) $step['app'], (string) $step['before'], false),
            'restore' => $this->restore($run, (int) $step['snapshot'], $user),
            default => throw new RuntimeException('That can’t be undone.'),
        };

        $steps = $run->steps;
        $steps[$nodeId]['undone'] = [...($steps[$nodeId]['undone'] ?? []), $kind];
        if ($kind === 'rollback') {
            $steps[$nodeId]['rolledBack'] = true;
        }
        $run->steps = $steps;
        $run->save();
        Activity::record($workspace, 'workflow.undo', $run->workflow->name, $job->machine, $user, ['run' => $run->id, 'step' => $option['title'], 'undo' => $kind, ...AgentRuns::meta(AgentRuns::of($run))]);

        return $job;
    }

    /** @param  array<string, mixed>  $rules */
    private function serviceAction(WorkflowRun $run, array $rules, string $action, User $user): DaemonJob
    {
        $machine = $this->machine($run, $rules);
        $key = $this->service($run, $rules);

        return $this->queue->queue($machine, $user, 'service_action', ['type' => 'service_action', 'service' => $key, 'action' => $action], $key);
    }

    /** @param  array<string, mixed>  $rules */
    private function release(WorkflowRun $run, array $rules, string $commit, User $user): DaemonJob
    {
        $machine = $this->machine($run, $rules);
        if (($reason = $this->queue->unavailable($machine, 'release')) !== null) {
            throw new RuntimeException($reason);
        }

        return $this->queue->queue($machine, $user, 'release', ReleaseSpec::job($run->workflow->workspace, $rules, $commit), $this->service($run, $rules), WorkflowEngine::JOB_TIMEOUT_MINUTES * 60 - 60);
    }

    private function restore(WorkflowRun $run, int $backupId, User $user): DaemonJob
    {
        $backup = Backup::query()->whereIn('machine_id', $run->workflow->workspace->machines()->select('id'))->find($backupId);
        if ($backup === null) {
            throw new RuntimeException('That snapshot is gone.');
        }

        return $this->backups->restore($backup, $user);
    }

    /** @param  array<string, mixed>  $rules */
    private function machine(WorkflowRun $run, array $rules): Machine
    {
        $id = ($rules['machine_id'] ?? null) === WorkflowSteps::FROM_TRIGGER ? ($run->trigger['data']['machine_id'] ?? null) : ($rules['machine_id'] ?? null);
        $machine = Machine::query()->where('workspace_id', $run->workflow->workspace_id)->find((int) $id);
        if ($machine === null) {
            throw new RuntimeException('That machine is gone.');
        }

        return $machine;
    }

    /** @param  array<string, mixed>  $rules */
    private function service(WorkflowRun $run, array $rules): string
    {
        $key = ($rules['service'] ?? null) === WorkflowSteps::FROM_TRIGGER ? ($run->trigger['data']['service_key'] ?? null) : ($rules['service'] ?? null);
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('That service is gone.');
        }

        return $key;
    }
}
