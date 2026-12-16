<?php

use App\Enums\Plan;
use App\Mcp\Tools\WorkflowTools;
use App\Models\Activity;
use App\Models\AgentFix;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Support\Fixes\FixActions;
use App\Support\Fixes\FixEvidence;
use App\Support\Workflows\AgentAccess;
use App\Support\Workflows\AgentUndo;
use App\Support\Workflows\WorkflowSteps;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response('ok')]);
    Notification::fake();
    $this->withoutDefer();
});

/** @return array{0: Workspace, 1: Machine} */
function apWorkspace(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $workspace->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:aaa', 'name' => 'shop', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine];
}

/** @param  list<array{0: string, 1: string, 2: array<string, mixed>, 3?: string, 4?: string}>  $steps */
function apFlow(Workspace $workspace, array $steps, string $access = 'off', string $name = 'Fix shop'): Workflow
{
    $nodes = [];
    $edges = [];
    foreach ($steps as $i => $step) {
        [$id, $kind, $rules] = $step;
        $nodes[] = ['id' => $id, 'kind' => $kind, 'x' => 0, 'y' => $i * 200, 'title' => '', 'description' => '', 'rules' => $rules];
        if (isset($step[3])) {
            $edges[] = ['id' => "e{$i}", 'source' => $step[3], 'port' => $step[4] ?? 'out', 'target' => $id];
        }
    }

    return $workspace->workflows()->create([
        'name' => $name, 'graph' => WorkflowSteps::clean(['nodes' => $nodes, 'edges' => $edges]), 'enabled' => false,
        'run_as' => $workspace->owner_id, 'trigger' => 'manual', 'agent_access' => $access,
    ]);
}

function apRestart(Workspace $workspace, Machine $machine, string $access = 'off'): Workflow
{
    return apFlow($workspace, [['t', 'trigger', ['event' => 'manual']], ['r', 'restart', ['machine_id' => $machine->id, 'service' => 'docker:aaa'], 't']], $access, 'Restart shop');
}

function apStop(Workspace $workspace, Machine $machine, string $access = 'ask'): Workflow
{
    return apFlow($workspace, [['t', 'trigger', ['event' => 'manual']], ['s', 'stop', ['machine_id' => $machine->id, 'service' => 'docker:aaa'], 't']], $access, 'Stop shop');
}

function apFinish(Machine $machine, DaemonJob $job, string $state = 'succeeded', array $extra = []): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => $state, 'log' => ['ok'], ...$extra]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('agent access is off by default, and a step that stops things holds it to ask', function () {
    [$workspace, $machine] = apWorkspace();

    $restart = apRestart($workspace, $machine);
    expect($restart->fresh()->agent_access)->toBe('off');

    $stop = apStop($workspace, $machine, 'auto');
    expect($stop->fresh()->agent_access)->toBe('ask')
        ->and(AgentAccess::ceiling($stop->graph))->toBe('ask')
        ->and(AgentAccess::destructiveKinds($stop->graph))->toBe(['stop'])
        ->and(AgentAccess::ceiling($restart->graph))->toBe('auto');

    foreach (['command', 'promote', 'copy_data', 'release', 'agent'] as $kind) {
        expect(AgentAccess::clamp('auto', ['nodes' => [['id' => 'x', 'kind' => $kind]], 'edges' => []]))->toBe('ask');
    }
});

test('a person sets agent access in the editor, and it is in the activity log', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);
    $stop = apStop($workspace, $machine, 'off');
    $url = $workspace->url()."/workflows/{$restart->id}";

    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('workflow.agentAccess', 'off')
        ->where('workflow.agentCeiling', 'auto'));

    $this->actingAs($workspace->owner)->put("{$url}/agent-access", ['access' => 'auto'])->assertRedirect();
    expect($restart->fresh()->agent_access)->toBe('auto')
        ->and(Activity::query()->where('action', 'workflow.agent_access')->sole()->meta)->toMatchArray(['access' => 'auto']);

    $this->actingAs($workspace->owner)->put($workspace->url()."/workflows/{$stop->id}/agent-access", ['access' => 'auto'])
        ->assertSessionHasErrors(['access' => 'It has a step that stops or replaces things, so agents always need a person to approve it.']);
    expect($stop->fresh()->agent_access)->toBe('off');

    $this->actingAs($workspace->owner)->get($workspace->url()."/workflows/{$stop->id}")->assertInertia(fn (Assert $page) => $page
        ->where('workflow.agentCeiling', 'ask')
        ->where('workflow.destructive', ['Stop service']));

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->put("{$url}/agent-access", ['access' => 'off'])->assertForbidden();
});

test('changing a workflow’s steps over MCP turns agent access off', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');
    $graph = $restart->graph;
    $graph['nodes'][1]['title'] = 'Restart it';

    $renamed = mcpCall($workspace, mcpKey($workspace), 'update_workflow', ['workflow' => $restart->id, 'name' => 'Restart the shop']);
    expect($renamed['error'])->toBeFalse()
        ->and($restart->fresh()->agent_access)->toBe('auto')
        ->and($renamed['data']['workflow']['agentAccess'])->toBe('auto');

    $saved = mcpCall($workspace, mcpKey($workspace), 'update_workflow', ['workflow' => $restart->id, 'graph' => $graph]);
    expect($saved['error'])->toBeFalse()
        ->and($restart->fresh()->agent_access)->toBe('off')
        ->and($saved['data']['note'])->toContain('agents may no longer run it');
});

test('run_workflow over MCP refuses a workflow agents may not run', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $restart->id]);
    expect($result['error'])->toBeTrue()
        ->and($result['data']['error'])->toContain('its agent access is off')
        ->and($restart->runs()->count())->toBe(0)
        ->and(DaemonJob::query()->count())->toBe(0);
});

test('an auto workflow runs at once, and the run and activity say which agent started it', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $restart->id, 'reason' => 'shop keeps timing out']);
    $run = $restart->runs()->sole();
    expect($result['error'])->toBeFalse()
        ->and($run->state)->toBe('running')
        ->and($run->agent)->toMatchArray(['kind' => 'mcp', 'name' => 'Test key', 'reason' => 'shop keeps timing out'])
        ->and(DaemonJob::query()->sole()->kind)->toBe('service_action')
        ->and($result['data']['run']['agent'])->toMatchArray(['kind' => 'mcp', 'name' => 'Test key', 'approval' => null]);

    expect(Activity::query()->where('action', 'workflow.run')->sole()->meta)
        ->toMatchArray(['run' => $run->id, 'agent' => 'mcp', 'agent_name' => 'Test key', 'via' => 'mcp']);
});

test('an ask workflow waits for a person instead of running', function () {
    config()->set('mcp.groups', [WorkflowTools::class]);
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);

    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => 'Stop shop', 'reason' => 'It is using all the memory', 'wait' => 2]);
    $run = $stop->runs()->sole();
    expect($result['error'])->toBeFalse()
        ->and($result['data']['waitingForApproval'])->toBeTrue()
        ->and($result['data']['note'])->toContain('waiting for a person to approve it')
        ->and($result['data']['run']['state'])->toBe('approval')
        ->and($result['data']['run']['agent']['steps'])->toBe([['id' => 's', 'kind' => 'stop', 'title' => 'Stop service', 'destructive' => true]])
        ->and($run->state)->toBe('approval')
        ->and($run->agent['approval'])->toBe(['state' => 'pending'])
        ->and(DaemonJob::query()->count())->toBe(0);

    expect(Activity::query()->where('action', 'workflow.ask')->sole()->meta)
        ->toMatchArray(['run' => $run->id, 'agent' => 'mcp', 'agent_name' => 'Test key']);
});

test('people, schedules and events are not agents', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine);

    $this->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$restart->id}/run")->assertRedirect();
    $run = $restart->runs()->sole();
    expect($run->state)->toBe('running')
        ->and($run->agent)->toBeNull()
        ->and(Activity::query()->where('action', 'workflow.run')->sole()->meta)->not->toHaveKey('agent');
});

function apAsk(Workspace $workspace, Workflow $workflow, string $reason = 'It is using all the memory'): WorkflowRun
{
    config()->set('mcp.groups', [WorkflowTools::class]);
    $result = mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $workflow->id, 'reason' => $reason]);
    expect($result['error'])->toBeFalse($result['text']);

    return $workflow->runs()->latest('id')->firstOrFail();
}

test('a waiting run shows on the workflow, the workflows list and home, with what the agent asked', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);

    $this->actingAs($workspace->owner)->get($workspace->url().'/workflows')->assertInertia(fn (Assert $page) => $page
        ->has('approvals', 1)
        ->where('approvals.0.id', $run->id)
        ->where('approvals.0.workflow', 'Stop shop')
        ->where('approvals.0.agent.name', 'Test key')
        ->where('approvals.0.agent.reason', 'It is using all the memory')
        ->where('approvals.0.agent.steps.0.title', 'Stop service'));

    $this->actingAs($workspace->owner)->get($workspace->url()."/workflows/{$stop->id}?run={$run->id}")->assertInertia(fn (Assert $page) => $page
        ->where('waiting', [$run->id])
        ->where('run.state', 'approval')
        ->where('run.agent.approval.state', 'pending')
        ->where('runs.0.agent', 'Test key'));

    $this->actingAs($workspace->owner)->get($workspace->url())->assertInertia(fn (Assert $page) => $page
        ->where('issues', fn ($issues) => collect($issues)->contains(fn ($i) => $i['id'] === 'agent-runs-waiting' && $i['detail'] === 'Test key wants to run Stop shop.')));
});

test('approving needs two-factor, then runs it as the workflow and records who approved it', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    $url = $workspace->url()."/workflows/{$stop->id}/runs/{$run->id}";

    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $this->actingAs($admin)->post("{$url}/approve")->assertSessionHasErrors('approve');
    expect($run->fresh()->state)->toBe('approval')->and(DaemonJob::query()->count())->toBe(0);

    $this->actingAs($workspace->owner)->post("{$url}/approve")->assertRedirect();
    $run->refresh();
    $job = DaemonJob::query()->sole();
    expect($run->state)->toBe('running')
        ->and($run->agent['approval'])->toMatchArray(['state' => 'approved', 'by' => $workspace->owner_id, 'byName' => $workspace->owner->name])
        ->and($job->only(['kind', 'workflow_run_id']))->toBe(['kind' => 'service_action', 'workflow_run_id' => $run->id])
        ->and($job->command['job']['action'])->toBe('stop');

    expect(Activity::query()->where('action', 'workflow.approve')->sole())
        ->user_id->toBe($workspace->owner_id)
        ->meta->toMatchArray(['run' => $run->id, 'agent' => 'mcp', 'agent_name' => 'Test key', 'approved_by' => $workspace->owner->name]);

    $this->actingAs($workspace->owner)->post("{$url}/approve")->assertSessionHasErrors(['approve' => 'This run isn’t waiting for approval any more.']);
    expect(DaemonJob::query()->count())->toBe(1);
});

test('declining runs nothing and records why; turning agent access off blocks approving', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    $url = $workspace->url()."/workflows/{$stop->id}/runs/{$run->id}";

    $stop->forceFill(['agent_access' => 'off'])->save();
    $this->actingAs($workspace->owner)->post("{$url}/approve")->assertSessionHasErrors('approve');

    $this->actingAs($workspace->owner)->post("{$url}/decline", ['why' => 'Not during the sale'])->assertRedirect();
    $run->refresh();
    expect($run->state)->toBe('cancelled')
        ->and($run->agent['approval'])->toMatchArray(['state' => 'declined', 'why' => 'Not during the sale'])
        ->and(DaemonJob::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'workflow.decline')->sole()->meta)->toMatchArray(['why' => 'Not during the sale', 'agent_name' => 'Test key']);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->post("{$url}/decline")->assertForbidden();
});

test('a request nobody answers expires after a day', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);

    $this->travel(25)->hours();
    $this->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$stop->id}/runs/{$run->id}/approve")
        ->assertSessionHasErrors(['approve' => 'This request expired: nobody approved it within 24 hours.']);

    $this->artisan('workflows:tick')->assertSuccessful();
    $run->refresh();
    expect($run->state)->toBe('cancelled')
        ->and($run->agent['approval']['state'])->toBe('expired')
        ->and(DaemonJob::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'workflow.expire')->sole()->meta)->toMatchArray(['run' => $run->id, 'agent' => 'mcp']);
});

test('the Fixes agent sees and may propose only workflows open to agents', function () {
    [$workspace, $machine] = apWorkspace();
    $open = apRestart($workspace, $machine, 'auto');
    $closed = apFlow($workspace, [['t', 'trigger', ['event' => 'manual']], ['r', 'restart', ['machine_id' => $machine->id, 'service' => 'docker:aaa'], 't']], 'off', 'Closed');

    $evidence = FixEvidence::gather($machine, 'docker:aaa');
    expect($evidence['workflows'])->toBe([['id' => $open->id, 'name' => 'Restart shop', 'steps' => ['Restart service']]]);

    $steps = FixActions::clean([
        ['type' => 'workflow', 'workflow' => $open->id, 'why' => 'Restarting fixes it'],
        ['type' => 'workflow', 'workflow' => $closed->id, 'why' => 'no'],
        ['type' => 'workflow', 'workflow' => 999999, 'why' => 'no'],
    ], $machine);
    expect($steps)->toBe([['type' => 'workflow', 'service' => '', 'service_name' => 'Restart shop', 'workflow' => $open->id, 'why' => 'Restarting fixes it']]);
});

test('approving a fix that runs a workflow starts it as the Fixes agent, and the fix waits for the run', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine, 'ask');
    $fix = AgentFix::query()->create([
        'workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'service_key' => 'docker:aaa', 'service_name' => 'shop',
        'state' => 'needs_approval', 'title' => 'shop leaks memory',
        'actions' => FixActions::clean([['type' => 'workflow', 'workflow' => $stop->id, 'why' => 'Stop it until the leak is fixed']], $machine),
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/fixes/{$fix->id}/approve")->assertRedirect();
    $run = $stop->runs()->sole();
    expect($run->state)->toBe('running')
        ->and($run->agent)->toMatchArray(['kind' => 'fixes', 'name' => 'Fixes agent', 'fix' => $fix->id, 'reason' => 'Stop it until the leak is fixed'])
        ->and($run->agent['approval'])->toMatchArray(['state' => 'approved', 'by' => $workspace->owner_id])
        ->and($run->trigger['data'])->toMatchArray(['machine_id' => $machine->id, 'service_key' => 'docker:aaa'])
        ->and($fix->refresh()->state)->toBe('running')
        ->and($fix->results[0])->toMatchArray(['state' => 'running', 'run' => $run->id]);
    expect(Activity::query()->where('action', 'workflow.run')->sole()->meta)->toMatchArray(['agent' => 'fixes', 'fix' => $fix->id, 'approved_by' => $workspace->owner->name]);

    apFinish($machine, DaemonJob::query()->sole());
    expect($run->refresh()->state)->toBe('succeeded')
        ->and($fix->refresh()->state)->toBe('fixed')
        ->and($fix->results[0]['state'])->toBe('succeeded');
});

test('a fix whose workflow was closed to agents meanwhile stops there', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');
    $fix = AgentFix::query()->create([
        'workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'state' => 'needs_approval', 'title' => 'shop is slow',
        'actions' => FixActions::clean([['type' => 'workflow', 'workflow' => $restart->id, 'why' => 'x']], $machine),
    ]);
    $restart->forceFill(['agent_access' => 'off'])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/fixes/{$fix->id}/approve")->assertRedirect();
    expect($fix->refresh()->state)->toBe('failed')
        ->and($fix->results[0]['message'])->toBe('Agents may no longer run that workflow, or it has problems to fix first.')
        ->and($restart->runs()->count())->toBe(0);
});

function apBackups(Workspace $workspace, Machine $machine): void
{
    $destination = new BackupDestination(['name' => 'R2', 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'b', 'access_key' => 'AKIA1', 'secret_key' => 'shh', 'path_style' => true, 'prefix' => 'p',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->status = 'ready';
    $destination->save();
    $machine->forceFill(['backup_destination_id' => $destination->id])->save();
}

function apApprove(Workspace $workspace, Workflow $workflow, WorkflowRun $run): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$workflow->id}/runs/{$run->id}/approve")->assertSessionHasNoErrors();
}

test('an agent’s run snapshots the service before a step that stops it, then runs the step', function () {
    [$workspace, $machine] = apWorkspace();
    apBackups($workspace, $machine);
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    apApprove($workspace, $stop, $run);

    $backupJob = DaemonJob::query()->sole();
    $backup = Backup::query()->sole();
    expect($backupJob->only(['kind', 'service', 'workflow_run_id', 'workflow_node']))->toBe(['kind' => 'backup_to', 'service' => 'docker:aaa', 'workflow_run_id' => $run->id, 'workflow_node' => 's'])
        ->and($run->refresh()->steps['s'])->toMatchArray(['state' => 'running', 'phase' => 'snapshot', 'backup' => $backup->id]);

    apFinish($machine, $backupJob, 'succeeded', ['result' => ['snapshot' => 'snap-1', 'bytes' => 10]]);
    $stopJob = DaemonJob::query()->where('kind', 'service_action')->sole();
    expect($stopJob->command['job']['action'])->toBe('stop')
        ->and($run->refresh()->steps['s'])->toMatchArray(['state' => 'running', 'snapshot' => $backup->id]);

    apFinish($machine, $stopJob);
    expect($run->refresh()->state)->toBe('succeeded')
        ->and($run->steps['s']['snapshot'])->toBe($backup->id);
});

test('when the snapshot fails the destructive step never runs', function () {
    [$workspace, $machine] = apWorkspace();
    apBackups($workspace, $machine);
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    apApprove($workspace, $stop, $run);

    apFinish($machine, DaemonJob::query()->sole(), 'failed', ['error' => ['message' => 'disk full', 'phase' => 'disk']]);
    $run->refresh();
    expect($run->state)->toBe('failed')
        ->and($run->steps['s']['message'])->toStartWith('The snapshot before this step failed, so it didn’t run')
        ->and(DaemonJob::query()->where('kind', 'service_action')->count())->toBe(0);
});

test('without backups set up, or for a person’s run, no snapshot is taken', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    apApprove($workspace, $stop, $run);
    expect(DaemonJob::query()->sole()->kind)->toBe('service_action')
        ->and($run->refresh()->steps['s'])->toHaveKey('snapshot', null);

    [$other, $otherMachine] = apWorkspace();
    apBackups($other, $otherMachine);
    $flow = apStop($other, $otherMachine);
    $this->actingAs($other->owner)->post($other->url()."/workflows/{$flow->id}/run")->assertRedirect();
    expect(DaemonJob::query()->where('machine_id', $otherMachine->id)->sole()->kind)->toBe('service_action');
});

test('an agent’s stop can be undone by starting it again, once, and it is in the activity log', function () {
    [$workspace, $machine] = apWorkspace();
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    apApprove($workspace, $stop, $run);
    apFinish($machine, DaemonJob::query()->sole());

    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url()."/workflows/{$stop->id}?run={$run->id}");
    $page()->assertInertia(fn (Assert $p) => $p->where('run.undo', [['node' => 's', 'title' => 'Stop service', 'kind' => 'start']]));

    $url = $workspace->url()."/workflows/{$stop->id}/runs/{$run->id}/undo/s";
    $this->actingAs($workspace->owner)->post($url, ['kind' => 'stop'])->assertSessionHasErrors(['undo' => 'That can’t be undone, or it was undone already.']);
    $this->actingAs($workspace->owner)->post($url, ['kind' => 'start'])->assertRedirect();

    $job = DaemonJob::query()->latest('created_at')->where('kind', 'service_action')->get()->first(fn (DaemonJob $j) => $j->command['job']['action'] === 'start');
    expect($job)->not->toBeNull()
        ->and(Activity::query()->where('action', 'workflow.undo')->sole()->meta)->toMatchArray(['run' => $run->id, 'undo' => 'start', 'agent' => 'mcp', 'agent_name' => 'Test key']);
    $page()->assertInertia(fn (Assert $p) => $p->where('run.undo', []));
    $this->actingAs($workspace->owner)->post($url, ['kind' => 'start'])->assertSessionHasErrors('undo');
});

test('a step with a snapshot can put it back, only when confirmed; a person’s own run offers no undo', function () {
    [$workspace, $machine] = apWorkspace();
    apBackups($workspace, $machine);
    $stop = apStop($workspace, $machine);
    $run = apAsk($workspace, $stop);
    apApprove($workspace, $stop, $run);
    apFinish($machine, DaemonJob::query()->sole(), 'succeeded', ['result' => ['snapshot' => 'snap-1', 'bytes' => 10]]);
    apFinish($machine, DaemonJob::query()->where('kind', 'service_action')->sole());

    expect(collect(AgentUndo::options($run->refresh()))->pluck('kind')->all())->toBe(['start', 'restore']);
    $url = $workspace->url()."/workflows/{$stop->id}/runs/{$run->id}/undo/s";
    $this->actingAs($workspace->owner)->post($url, ['kind' => 'restore'])->assertSessionHasErrors('confirm');
    $this->actingAs($workspace->owner)->post($url, ['kind' => 'restore', 'confirm' => true])->assertRedirect();
    $restore = DaemonJob::query()->where('kind', 'restore')->sole();
    expect($restore->command['job'])->toMatchArray(['service' => 'docker:aaa', 'snapshot' => 'snap-1']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$stop->id}/run")->assertRedirect();
    expect(AgentUndo::options($stop->runs()->latest('id')->first()))->toBe([]);
});

test('the activity log can be narrowed to what agents did, by kind of agent', function () {
    [$workspace, $machine] = apWorkspace();
    $restart = apRestart($workspace, $machine, 'auto');
    config()->set('mcp.groups', [WorkflowTools::class]);
    mcpCall($workspace, mcpKey($workspace), 'run_workflow', ['workflow' => $restart->id]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/workflows/{$restart->id}/run")->assertRedirect();
    $fix = AgentFix::query()->create(['workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'state' => 'needs_approval', 'title' => 'x', 'actions' => []]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/fixes/{$fix->id}/decline")->assertRedirect();

    $actions = fn (string $agent) => $this->actingAs($workspace->owner)->get($workspace->url()."/activity?agent={$agent}")
        ->assertOk()->inertiaProps('entries');

    expect(collect($actions('mcp'))->pluck('action')->all())->toBe(['workflow.run'])
        ->and(collect($actions('fixes'))->pluck('action')->all())->toBe(['fix.decline'])
        ->and(collect($actions('any'))->pluck('action')->all())->toBe(['fix.decline', 'workflow.run'])
        ->and(collect($actions('assistant'))->all())->toBe([]);
    $this->actingAs($workspace->owner)->get($workspace->url().'/activity?agent=robots')->assertSessionHasErrors('agent');
});

test('workflows made before agent access existed ask first, and new ones start off', function () {
    [$workspace, $machine] = apWorkspace();
    $existing = apRestart($workspace, $machine);

    $migration = require database_path('migrations/2026_12_31_020000_add_agent_access_to_workflows.php');
    $migration->down();
    $migration->up();

    $new = $workspace->workflows()->create(['name' => 'New', 'graph' => $existing->graph, 'enabled' => false, 'run_as' => $workspace->owner_id, 'trigger' => 'manual']);

    expect($existing->refresh()->agent_access)->toBe('ask')
        ->and($new->refresh()->agent_access)->toBe('off');
});
