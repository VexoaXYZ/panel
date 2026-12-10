<?php

namespace App\Support\Fixes;

use App\Enums\WorkspacePermission;
use App\Models\Activity;
use App\Models\AgentFix;
use App\Models\DaemonJob;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Support\DaemonJobQueue;
use App\Support\Workflows\AgentRuns;
use App\Support\Workflows\WorkflowEngine;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FixRunner
{
    public function __construct(private readonly DaemonJobQueue $queue, private readonly WorkflowEngine $engine) {}

    /** @throws RuntimeException */
    public function approve(AgentFix $fix, User $user): void
    {
        if ($fix->state !== 'needs_approval') {
            throw new RuntimeException('This fix isn’t waiting for approval any more.');
        }
        if ($fix->machine->workspace_id !== $fix->workspace_id) {
            throw new RuntimeException('This machine moved to another workspace.');
        }
        if (($reason = $this->queue->unavailable($fix->machine)) !== null) {
            throw new RuntimeException($reason);
        }

        $won = AgentFix::query()->whereKey($fix->id)->where('state', 'needs_approval')
            ->update(['state' => 'running', 'decided_by' => $user->id, 'decided_at' => now(), 'results' => json_encode([])]);
        if ($won === 0) {
            throw new RuntimeException('This fix isn’t waiting for approval any more.');
        }
        $fix->refresh();
        Activity::record($fix->workspace_id, 'fix.approve', $fix->title ?? 'A fix', $fix->machine, $user, ['fix' => $fix->id, 'steps' => count($fix->actions ?? []), 'agent' => 'fixes', 'agent_name' => 'Fixes agent']);
        $this->next($fix, $user);
    }

    public function decline(AgentFix $fix, User $user): void
    {
        if ($fix->state !== 'needs_approval') {
            throw new RuntimeException('This fix isn’t waiting for approval any more.');
        }
        $fix->forceFill(['state' => 'declined', 'decided_by' => $user->id, 'decided_at' => now(), 'finished_at' => now()])->save();
        Activity::record($fix->workspace_id, 'fix.decline', $fix->title ?? 'A fix', $fix->machine, $user, ['fix' => $fix->id, 'agent' => 'fixes', 'agent_name' => 'Fixes agent']);
    }

    public function jobFinished(DaemonJob $job): void
    {
        DB::transaction(function () use ($job) {
            $fix = AgentFix::query()->lockForUpdate()->find($job->agent_fix_id);
            if ($fix === null || $fix->state !== 'running') {
                return;
            }
            $results = $fix->results ?? [];
            $i = collect($results)->search(fn ($r) => ($r['job'] ?? null) === $job->id);
            if ($i === false || ($results[$i]['state'] ?? null) !== 'running') {
                return;
            }

            $exit = $job->result['exit_code'] ?? null;
            $ok = $job->state === 'succeeded' && ($exit === null || (int) $exit === 0);
            $results[$i]['state'] = $ok ? 'succeeded' : 'failed';
            $results[$i]['message'] = $ok ? 'Done' : ($exit !== null && $job->state === 'succeeded'
                ? 'The command stopped with exit code '.(int) $exit.'.'
                : (is_array($job->error) && filled($job->error['message'] ?? null) ? mb_substr((string) $job->error['message'], 0, 300) : 'It failed on the machine.'));
            $results[$i]['log'] = array_map(fn ($l) => mb_substr((string) $l, 0, 300), array_slice(array_values(array_filter($job->log ?? [], 'is_string')), -10));
            $fix->results = $results;

            if (! $ok) {
                $fix->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
                Activity::system($fix->workspace_id, 'fix.failed', $fix->title ?? 'A fix', $fix->machine, ['fix' => $fix->id, 'agent' => 'fixes', 'agent_name' => 'Fixes agent']);

                return;
            }
            $fix->save();
            $this->next($fix, $fix->decider);
        });
    }

    /** Moves a fix on once the workflow one of its steps ran has finished. */
    public function workflowFinished(WorkflowRun $run): void
    {
        $fixId = (int) ($run->agent['fix'] ?? 0);
        if ($fixId === 0 || ! $run->finished()) {
            return;
        }

        DB::transaction(function () use ($run, $fixId) {
            $fix = AgentFix::query()->lockForUpdate()->find($fixId);
            if ($fix === null || $fix->state !== 'running') {
                return;
            }
            $results = $fix->results ?? [];
            $i = collect($results)->search(fn ($r) => ($r['run'] ?? null) === $run->id);
            if ($i === false || ($results[$i]['state'] ?? null) !== 'running') {
                return;
            }

            $ok = $run->state === 'succeeded';
            $failed = collect($run->steps)->first(fn ($s) => ($s['unhandled'] ?? false) === true);
            $results[$i]['state'] = $ok ? 'succeeded' : 'failed';
            $results[$i]['message'] = match (true) {
                $ok => 'Done',
                $run->state === 'cancelled' => 'Its run was cancelled.',
                default => 'The workflow failed: '.mb_substr((string) ($failed['message'] ?? 'its run says why.'), 0, 300),
            };
            $fix->results = $results;

            if (! $ok) {
                $fix->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
                Activity::system($fix->workspace_id, 'fix.failed', $fix->title ?? 'A fix', $fix->machine, ['fix' => $fix->id, 'agent' => 'fixes', 'agent_name' => 'Fixes agent']);

                return;
            }
            $fix->save();
            $this->next($fix, $fix->decider);
        });
    }

    /**
     * Starts the workflow a step names. The person who approved the fix
     * approved this step too, so an "ask" workflow doesn't ask again.
     *
     * @param  array<string, mixed>  $step
     * @param  list<array<string, mixed>>  $results
     */
    private function runWorkflow(AgentFix $fix, User $user, array $step, array $results): void
    {
        $workflow = Workflow::query()->where('workspace_id', $fix->workspace_id)->find((int) $step['workflow']);
        $run = $workflow === null ? null : $this->engine->start($workflow, 'manual', 'Asked by the Fixes agent', array_filter([
            'machine_id' => $fix->machine_id,
            'machine' => $fix->machine->name,
            'service_key' => $fix->service_key,
            'service' => $fix->service_name,
            'fix' => $fix->id,
        ], fn ($v) => $v !== null), $user, agent: [
            'kind' => 'fixes',
            'name' => 'Fixes agent',
            'fix' => $fix->id,
            'reason' => AgentRuns::reason(($step['why'] ?? '') !== '' ? $step['why'] : $fix->title),
            'approval' => ['state' => 'approved', 'by' => $user->id, 'byName' => $user->name, 'at' => ($fix->decided_at ?? now())->toIso8601String()],
        ]);
        if ($run === null) {
            $results[] = ['state' => 'failed', 'message' => $workflow === null ? 'That workflow is gone.' : 'It has run '.Workflow::RUNS_PER_HOUR.' times in the last hour, or the plan doesn’t include workflows.'];
            $fix->forceFill(['results' => $results, 'state' => 'failed', 'finished_at' => now()])->save();

            return;
        }

        $results[] = ['state' => 'running', 'run' => $run->id, 'workflow' => $run->workflow_id];
        $fix->forceFill(['results' => $results])->save();
        if ($run->finished()) {
            $this->workflowFinished($run);
        }
    }

    private function next(AgentFix $fix, ?User $user): void
    {
        $results = $fix->results ?? [];
        $i = count($results);
        $steps = $fix->actions ?? [];
        if ($i >= count($steps)) {
            $fix->forceFill(['state' => 'fixed', 'finished_at' => now()])->save();
            Activity::system($fix->workspace_id, 'fix.done', $fix->title ?? 'A fix', $fix->machine, ['fix' => $fix->id, 'agent' => 'fixes', 'agent_name' => 'Fixes agent']);

            return;
        }

        $step = FixActions::clean([$steps[$i]], $fix->machine)[0] ?? null;
        $allowed = $user !== null
            && $fix->workspace->allows($user, WorkspacePermission::ManageMachines)
            && $user->hasEnabledTwoFactorAuthentication();
        if (! $allowed || $step === null || $fix->machine->workspace_id !== $fix->workspace_id) {
            $results[] = ['state' => 'failed', 'message' => match (true) {
                ! $allowed => 'Whoever approved it can’t act on the machine any more.',
                $step === null && ($steps[$i]['type'] ?? null) === 'workflow' => 'Agents may no longer run that workflow, or it has problems to fix first.',
                $step === null => 'That service isn’t on the machine, or isn’t managed by ServerOS, any more.',
                default => 'The machine moved to another workspace.',
            }];
            $fix->forceFill(['results' => $results, 'state' => 'failed', 'finished_at' => now()])->save();

            return;
        }

        if ($step['type'] === 'workflow') {
            $this->runWorkflow($fix, $user, $step, $results);

            return;
        }

        [$kind, $job] = FixActions::job($step);
        try {
            $record = $this->queue->queue($fix->machine, $user, $kind, $job, $step['service']);
        } catch (RuntimeException $e) {
            $results[] = ['state' => 'failed', 'message' => $e->getMessage()];
            $fix->forceFill(['results' => $results, 'state' => 'failed', 'finished_at' => now()])->save();

            return;
        }
        $record->forceFill(['agent_fix_id' => $fix->id])->save();
        $results[] = ['state' => 'running', 'job' => $record->id];
        $fix->forceFill(['results' => $results])->save();
    }
}
