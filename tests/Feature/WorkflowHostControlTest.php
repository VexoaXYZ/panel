<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\ProjectNode;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Support\Workflows\AgentRuns;
use App\Support\Workflows\WorkflowEngine;
use App\Support\Workflows\WorkflowSteps;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

const WHC_REPO = 'https://github.com/acme/shop';

const WHC_OTHER_REPO = 'https://git.example.net/someone/else.git';

/** @param  array<string, mixed>  $job */
function whcDeployed(Machine $machine, string $service, array $job): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $machine->workspace->owner_id,
        'kind' => 'deploy', 'service' => $service, 'state' => 'succeeded', 'log' => [], 'result' => [],
        'command' => ['job' => ['type' => 'deploy', 'service' => $service, ...$job]],
    ]);
}

/**
 * Production and its copy Staging. The app in both runs its repository's
 * own Compose file, deployed from the dashboard by the owner.
 *
 * @return array{0: Workspace, 1: Machine, 2: Project, 3: ProjectEnvironment, 4: ProjectEnvironment}
 */
function whcProject(): array
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    Notification::fake();
    test()->withoutDefer();

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => 'v0.2.0', 'facts' => ['docker_version' => '27.3.1'],
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => []],
    ])->save();

    $project = $workspace->projects()->create(['name' => 'Shop']);
    $production = $project->production();
    $staging = $project->environments()->create(['name' => 'Staging', 'position' => 1, 'source_id' => $production->id]);

    $compose = ['repo' => WHC_REPO, 'files' => [], 'compose_file' => 'compose.yaml', 'dockerfile' => null, 'port' => 3000];
    whcDeployed($machine, 'shop', [...$compose, 'commit' => str_repeat('a', 40), 'env' => ['APP_ENV' => 'production'], 'domains' => ['shop.example.com']]);
    whcDeployed($machine, 'shop-staging', [...$compose, 'commit' => str_repeat('b', 40), 'env' => ['APP_ENV' => 'staging'], 'domains' => []]);

    $node = fn (ProjectEnvironment $env, string $name, ?ProjectNode $origin) => tap(new ProjectNode, fn (ProjectNode $n) => $n->forceFill([
        'project_id' => $project->id, 'environment_id' => $env->id, 'machine_id' => $machine->id,
        'name' => $name, 'kind' => 'app', 'template' => null, 'origin_id' => $origin?->id,
    ])->save());
    $app = $node($production, 'shop', null);
    $node($staging, 'shop-staging', $app);

    return [$workspace, $machine, $project, $production, $staging];
}

/**
 * @param  array<string, mixed>  $rules
 * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
 */
function whcGraph(string $kind, array $rules, string $event = 'manual'): array
{
    return [
        'nodes' => [
            ['id' => 't', 'kind' => 'trigger', 'rules' => ['event' => $event]],
            ['id' => 's', 'kind' => $kind, 'rules' => $rules],
        ],
        'edges' => [['source' => 't', 'port' => 'out', 'target' => 's']],
    ];
}

/** A workflow the owner saved in the dashboard. */
function whcOwnersWorkflow(Workspace $workspace, string $kind, array $rules, string $event = 'manual'): Workflow
{
    $created = test()->actingAs($workspace->owner)->post($workspace->url().'/workflows', ['template' => 'blank']);
    $created->assertRedirect();
    $workflow = $workspace->workflows()->latest('id')->firstOrFail();
    $workflow->forceFill(['name' => 'Ship', 'graph' => WorkflowSteps::clean(whcGraph($kind, $rules, $event)), 'trigger' => $event, 'enabled' => true])->save();
    auth()->logout();

    return $workflow->refresh();
}

function whcProductionDeploys(Machine $machine): int
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', 'shop')->where('state', 'queued')->count();
}

test('a workflow saved and run by a key that can’t run commands promotes nothing into an app that runs its own Compose file', function () {
    [$workspace, $machine, $project, $production, $staging] = whcProject();
    $writeOnly = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]);

    // The staging copy becomes a Dockerfile app from another repository: nothing there controls the machine.
    $replaced = mcpCall($workspace, $writeOnly, 'deploy_from_git', [
        'machine' => 'web-1', 'repo' => WHC_OTHER_REPO, 'ref' => str_repeat('c', 40), 'name' => 'shop-staging', 'port' => 3000, 'replace' => true,
    ]);
    expect($replaced['error'])->toBeFalse($replaced['text']);
    DaemonJob::query()->findOrFail($replaced['data']['jobId'])->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();

    expect(mcpCall($workspace, $writeOnly, 'create_workflow', ['template' => 'blank', 'name' => 'Ship'])['error'])->toBeFalse();
    $saved = mcpCall($workspace, $writeOnly, 'update_workflow', ['workflow' => 'Ship', 'graph' => whcGraph('promote', ['project' => $project->id, 'from' => $staging->id, 'to' => $production->id])]);
    expect($saved['error'])->toBeFalse($saved['text'])
        ->and($workspace->workflows()->sole()->host_control)->toBeFalse();

    $workspace->workflows()->sole()->forceFill(['agent_access' => 'ask'])->save();
    $ran = mcpCall($workspace, $writeOnly, 'run_workflow', ['workflow' => 'Ship']);
    expect($ran['error'])->toBeFalse($ran['text']);
    // A person's approval runs it with the access the asking key had.
    app(AgentRuns::class)->approve(WorkflowRun::query()->latest('id')->firstOrFail(), $workspace->owner);

    $run = WorkflowRun::query()->latest('id')->firstOrFail();
    expect(whcProductionDeploys($machine))->toBe(0)
        ->and($run->host_control)->toBeFalse()
        ->and($run->steps['s']['state'])->toBe('failed')
        ->and($run->steps['s']['message'])->toContain('Nothing was promoted');

    // On its schedule, with no key in sight, it still deploys nothing there.
    app(WorkflowEngine::class)->start($workspace->workflows()->sole(), 'schedule', 'On schedule', limited: false);
    expect(whcProductionDeploys($machine))->toBe(0);
});

test('the owner’s workflow doesn’t carry another repository into the Compose app when nobody is looking', function () {
    [$workspace, $machine, $project, $production, $staging] = whcProject();
    $workflow = whcOwnersWorkflow($workspace, 'promote', ['project' => $project->id, 'from' => $staging->id, 'to' => $production->id], 'schedule');
    expect($workflow->host_control)->toBeTrue();

    $writeOnly = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]);
    foreach ([WHC_OTHER_REPO, WHC_REPO.'.git'] as $repo) {
        $replaced = mcpCall($workspace, $writeOnly, 'deploy_from_git', [
            'machine' => 'web-1', 'repo' => $repo, 'ref' => str_repeat('c', 40), 'name' => 'shop-staging', 'port' => 3000, 'replace' => true,
        ]);
        expect($replaced['error'])->toBeFalse($replaced['text']);
        DaemonJob::query()->findOrFail($replaced['data']['jobId'])->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();

        $run = app(WorkflowEngine::class)->start($workflow, 'schedule', 'On schedule', limited: false);
        expect(whcProductionDeploys($machine))->toBe(0)
            ->and($run->steps['s']['state'])->toBe('failed')
            ->and($run->steps['s']['message'])->toContain('doesn’t run that repository’s Compose file');
    }
});

test('the owner’s workflow still promotes a Compose app from its own copy, but not for a key that can’t run commands', function () {
    [$workspace, $machine, $project, $production, $staging] = whcProject();
    $workflow = whcOwnersWorkflow($workspace, 'promote', ['project' => $project->id, 'from' => $staging->id, 'to' => $production->id]);

    $workflow->forceFill(['agent_access' => 'ask'])->save();
    $ran = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'run_workflow', ['workflow' => 'Ship']);
    expect($ran['error'])->toBeFalse($ran['text']);
    app(AgentRuns::class)->approve(WorkflowRun::query()->latest('id')->firstOrFail(), $workspace->owner);
    expect(whcProductionDeploys($machine))->toBe(0)
        ->and(WorkflowRun::query()->latest('id')->firstOrFail()->steps['s']['state'])->toBe('failed')
        ->and($workflow->refresh()->host_control)->toBeTrue();

    $run = app(WorkflowEngine::class)->start($workflow, 'schedule', 'On schedule', limited: false);
    $deploy = DaemonJob::query()->where('machine_id', $machine->id)->where('service', 'shop')->where('state', 'queued')->sole();
    expect($run->steps['s']['state'])->toBe('running')
        ->and($deploy->command['job']['compose_file'])->toBe('compose.yaml')
        ->and($deploy->command['job']['repo'])->toBe(WHC_REPO)
        ->and($deploy->command['job']['commit'])->toBe(str_repeat('b', 40));
});

test('saving the owner’s workflow through a key that can’t run commands takes its access away, and saving it in the dashboard gives it back', function () {
    [$workspace, , $project, $production, $staging] = whcProject();
    $workflow = whcOwnersWorkflow($workspace, 'promote', ['project' => $project->id, 'from' => $staging->id, 'to' => $production->id]);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);

    $saved = mcpCall($workspace, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE]), 'update_workflow', ['workflow' => 'Ship', 'description' => 'Mine now']);
    expect($saved['error'])->toBeFalse($saved['text'])
        ->and($workflow->refresh()->host_control)->toBeFalse();

    $this->actingAs($workspace->owner)->put($workspace->url()."/workflows/{$workflow->id}", [
        'name' => 'Ship', 'description' => null, 'enabled' => true, 'graph' => $workflow->graph,
    ])->assertSessionHasNoErrors();
    expect($workflow->refresh()->host_control)->toBeTrue();
});

test('a redeploy step takes a new commit for a Compose app only from a push, and never for a key that can’t run commands', function () {
    [$workspace, $machine] = whcProject();
    $rules = ['machine_id' => $machine->id, 'service' => 'shop'];
    $workflow = whcOwnersWorkflow($workspace, 'redeploy', $rules, 'webhook');
    $data = ['repo' => 'acme/shop', 'commit' => str_repeat('d', 40)];

    $run = app(WorkflowEngine::class)->start($workflow, 'webhook', 'Webhook', $data, limited: false);
    expect(whcProductionDeploys($machine))->toBe(0)
        ->and($run->steps['s']['state'])->toBe('failed')
        ->and($run->steps['s']['message'])->toContain('only when it starts from a push');

    $run = app(WorkflowEngine::class)->start($workflow, 'git.push', 'Push', $data, limited: false);
    expect($run->steps['s']['state'])->toBe('running')
        ->and(DaemonJob::query()->where('service', 'shop')->where('state', 'queued')->sole()->command['job']['commit'])->toBe(str_repeat('d', 40));
    DaemonJob::query()->where('state', 'queued')->update(['state' => 'succeeded']);

    // Saved through a key that can't run commands, it doesn't even send the app again as it was.
    $writeOnly = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]);
    expect(mcpCall($workspace, $writeOnly, 'create_workflow', ['template' => 'blank', 'name' => 'Again'])['error'])->toBeFalse();
    $saved = mcpCall($workspace, $writeOnly, 'update_workflow', ['workflow' => 'Again', 'graph' => whcGraph('redeploy', $rules)]);
    expect($saved['error'])->toBeFalse($saved['text']);
    $workspace->workflows()->where('name', 'Again')->sole()->forceFill(['agent_access' => 'auto'])->save();
    $ran = mcpCall($workspace, $writeOnly, 'run_workflow', ['workflow' => 'Again']);
    expect($ran['error'])->toBeFalse($ran['text'])
        ->and(whcProductionDeploys($machine))->toBe(0)
        ->and(WorkflowRun::query()->latest('id')->firstOrFail()->steps['s']['message'])->toContain('root access');
});
