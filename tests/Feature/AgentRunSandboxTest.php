<?php

/*
 * On a daemon that can (DAEMON_AGENT_RUN_SINCE), each agent run gets a fresh container of
 * its own (the agent_run job): the daemon clones the repository outside it, and it reaches
 * only its model's API, GitHub, package registries and the hosts the person allowed. Older
 * daemons keep running agents in the Coding agent's shared container (service_exec).
 */

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AgentTask;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Workflows\AgentSpec;
use App\Support\Workflows\WorkflowEngine;
use App\Support\Workflows\WorkflowSteps;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('serveros.agents', true);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.agent_run_since', '0.1.1-pre.60');
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github_app', [
        'id' => '12345', 'slug' => 'serveros', 'client_id' => 'Iv1.abc', 'client_secret' => 'shh',
        'private_key' => base64_encode($pem),
    ]);
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_read_token']),
        '*' => Http::response('ok'),
    ]);
    Notification::fake();
    $this->withoutDefer();
});

/** @return array{0: Workspace, 1: Machine} */
function sandboxWorkspace(string $daemon = '0.1.1-pre.60'): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $workspace->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $workspace->githubInstallations()->create(['installation_id' => 42, 'account_login' => 'acme', 'account_type' => 'Organization']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => $daemon,
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:agent1', 'name' => 'coding-agent-agent-1', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine];
}

/** @param  array<string, mixed>  $agent */
function sandboxFlow(Workspace $workspace, Machine $machine, array $agent = []): Workflow
{
    $graph = WorkflowSteps::clean(['nodes' => [
        ['id' => 't', 'kind' => 'trigger', 'x' => 0, 'y' => 0, 'title' => '', 'description' => '', 'rules' => ['event' => 'manual']],
        ['id' => 'fix', 'kind' => 'agent', 'x' => 0, 'y' => 200, 'title' => '', 'description' => '', 'rules' => [
            'machine_id' => $machine->id,
            'service' => 'docker:agent1',
            'agent' => 'claude',
            'prompt' => 'Fix the failing build.',
            'repo' => 'acme/shop',
            'branch' => 'main',
            'pull_request' => true,
            'minutes' => 15,
            ...$agent,
        ]],
    ], 'edges' => [
        ['id' => 'e1', 'source' => 't', 'port' => 'out', 'target' => 'fix'],
    ]]);

    return $workspace->workflows()->create([
        'name' => 'Fix builds', 'graph' => $graph, 'enabled' => true, 'run_as' => $workspace->owner_id, 'trigger' => 'manual',
    ]);
}

function sandboxJobDone(Machine $machine, DaemonJob $job, array $log, int $exit = 0): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'log' => $log, 'result' => ['exit_code' => $exit]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('on an up-to-date daemon an agent step runs in a fresh container, cloned outside it, with an allow list', function () {
    [$workspace, $machine] = sandboxWorkspace();
    $workflow = sandboxFlow($workspace, $machine, ['allow_hosts' => 'api.example.com, *.cdn.example.com']);

    $run = app(WorkflowEngine::class)->start($workflow, 'manual', 'Run by hand', [], $workspace->owner);
    $job = DaemonJob::query()->sole();
    $spec = $job->command['job'];

    expect($job->kind)->toBe('agent_run')
        ->and($run->steps['fix']['isolation'])->toBe('container')
        ->and($run->steps['fix']['message'])->toContain('in a fresh container on web-1')
        ->and($run->steps['fix']['timeout'])->toBe(30)
        ->and($job->command['timeout_secs'])->toBe(15 * 60 + 660)
        ->and($spec['type'])->toBe('agent_run')
        ->and($spec['run'])->toBe("wf{$run->id}-fix")
        ->and($spec['service'])->toBe('docker:agent1')
        ->and($spec['tools'])->toBe(['/opt/agent'])
        ->and($spec['timeout_secs'])->toBe(15 * 60)
        ->and($spec['command'])->toBe('exec sh -c "$SERVEROS_AGENT_SCRIPT" serveros-agent')
        // The daemon clones with the token; it never goes into the container.
        ->and($spec['checkout'])->toBe(['repo' => 'https://github.com/acme/shop.git', 'branch' => 'main', 'token' => 'ghs_read_token'])
        ->and($spec['env'])->not->toHaveKey('SERVEROS_GH_TOKEN')
        ->and(json_encode($spec['env']))->not->toContain('ghs_read_token')
        ->and($spec['env']['SERVEROS_AGENT_HANDOFF'])->toBe('1')
        ->and($spec['service_env'])->toContain('PATH', 'ANTHROPIC_API_KEY')
        ->not->toContain('GH_TOKEN')
        ->and($spec['allow_hosts'])->toContain('api.anthropic.com', 'github.com', 'registry.npmjs.org', 'pypi.org', 'crates.io', 'proxy.golang.org', 'repo.packagist.org', 'rubygems.org', 'api.example.com', '*.cdn.example.com')
        ->not->toContain('api.openai.com');

    // Audited as a command run on the machine, with what it could reach.
    $activity = Activity::query()->where('action', 'console.command')->sole();
    expect($activity->meta['isolated'])->toBeTrue()
        ->and($activity->meta['allowed'])->toContain('api.example.com');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens')
        && $r['permissions'] === ['contents' => 'read', 'metadata' => 'read']);
});

test('an older daemon keeps the shared container, and the step says so', function () {
    [$workspace, $machine] = sandboxWorkspace('0.1.1-pre.59');
    $workflow = sandboxFlow($workspace, $machine);

    $run = app(WorkflowEngine::class)->start($workflow, 'manual', 'Run by hand', [], $workspace->owner);
    $job = DaemonJob::query()->sole();

    expect(DaemonJobQueue::canRunIsolatedAgents($machine))->toBeFalse()
        ->and($job->kind)->toBe('service_exec')
        ->and($job->command['job'])->not->toHaveKey('allow_hosts')
        ->and($job->command['job']['env']['SERVEROS_GH_TOKEN'])->toBe('ghs_read_token')
        ->and($run->steps['fix']['isolation'])->toBe('shared')
        ->and($run->steps['fix']['timeout'])->toBe(20);

    // The editor knows which machines run agents the old way, to say so.
    $this->actingAs($workspace->owner)->get($workspace->url("/workflows/{$workflow->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('options.machines.0.isolates', false));
});

test('the hosts the proxy blocked land on the step, from the daemon’s line only', function () {
    [$workspace, $machine] = sandboxWorkspace();
    $workflow = sandboxFlow($workspace, $machine, ['pull_request' => false]);
    $run = app(WorkflowEngine::class)->start($workflow, 'manual', 'Run by hand', [], $workspace->owner);
    $job = DaemonJob::query()->sole();

    sandboxJobDone($machine, $job, [
        '::serveros-model:: claude-haiku-5-5',
        '::serveros-summary::',
        'Looked into it.',
        '::serveros-blocked:: evil.example.com files.example.org host.docker.internal:11434 <script>',
    ]);

    $step = $run->fresh()->steps['fix'];
    expect($step['state'])->toBe('succeeded')
        ->and($step['isolation'])->toBe('container')
        ->and($step['blocked'])->toBe(['evil.example.com', 'files.example.org', 'host.docker.internal:11434'])
        ->and($step['summary'])->toBe('Looked into it.');

    // A shared container's output can't claim to have been blocked.
    $job->forceFill(['kind' => 'service_exec'])->save();
    expect(AgentSpec::outcome($job)['blocked'])->toBe([]);
});

test('Also allow takes host names only, and each agent reaches its own model’s API', function () {
    expect(AgentSpec::problem(['prompt' => 'x', 'allow_hosts' => 'api.example.com, *.example.org registry.local:5000']))->toBeNull()
        ->and(AgentSpec::problem(['prompt' => 'x', 'allow_hosts' => 'https://api.example.com']))->toContain('Also allow takes host names')
        ->and(AgentSpec::problem(['prompt' => 'x', 'allow_hosts' => 'a b/c']))->toContain('Also allow takes host names')
        ->and(AgentSpec::problem(['prompt' => 'x', 'allow_hosts' => '*']))->toContain('Also allow takes host names')
        ->and(AgentSpec::problem(['prompt' => 'x', 'allow_hosts' => implode(',', array_map(fn ($i) => "h{$i}.example.com", range(1, AgentSpec::MAX_ALLOW + 1)))]))->toContain('Also allow takes host names');

    expect(AgentSpec::allowHosts('codex', '', null, []))->toContain('api.openai.com')->not->toContain('api.anthropic.com')
        ->and(AgentSpec::allowHosts('opencode', 'openrouter/qwen', null, []))->toContain('openrouter.ai', 'models.dev')
        ->and(AgentSpec::allowHosts('opencode', 'ollama/qwen3-coder:30b', null, []))->toContain('host.docker.internal:11434')
        ->and(AgentSpec::allowHosts('opencode', 'ollama/qwen3-coder:30b', 'https://ollama.example.com', []))->toContain('ollama.example.com:443')
        ->and(AgentSpec::allowHosts('claude', '', null, ['allow_hosts' => 'API.Example.com']))->toContain('api.example.com')
        ->and(AgentSpec::allowHosts('claude', '', null, []))->not->toContain('registry-1.docker.io', 'ghcr.io');
});

test('the script works in the daemon’s checkout when it has one, and clones only when it doesn’t', function () {
    $script = AgentSpec::script();

    expect($script)->toContain('work="$SERVEROS_AGENT_WORK"')
        ->toContain('cd "$SERVEROS_AGENT_CHECKOUT"')
        ->toContain('elif [ -n "${SERVEROS_AGENT_REPO:-}" ]; then');
});

test('an agent task takes Also allow, shows how each run was isolated, and stopping one cancels its job', function () {
    [$workspace, $machine] = sandboxWorkspace();

    $this->actingAs($workspace->owner)->post($workspace->url().'/agents', [
        'prompt' => 'Fix the coupon total at checkout.',
        'machine_id' => $machine->id,
        'service' => 'docker:agent1',
        'agent' => 'claude',
        'repo' => 'acme/shop',
        'branch' => 'main',
        'pull_request' => true,
        'agents' => 1,
        'allow_hosts' => 'api.stripe.com',
    ])->assertRedirect();

    $task = AgentTask::query()->sole();
    $job = DaemonJob::query()->sole();
    expect($job->kind)->toBe('agent_run')
        ->and($job->command['job']['allow_hosts'])->toContain('api.stripe.com');

    $this->actingAs($workspace->owner)->get($workspace->url("/agents/{$task->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('task.isolates', true)
            ->where('task.agents.0.isolation', 'container')
            ->where('task.agents.0.blocked', []));

    $this->actingAs($workspace->owner)->post($workspace->url("/agents/{$task->id}/stop"))->assertRedirect();

    // The daemon stops the run and removes its container; nothing is sent to the shared one.
    expect($job->fresh()->state)->toBe('cancelled')
        ->and(DaemonJob::query()->where('kind', 'service_exec')->count())->toBe(0);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/control') && ($r['control']['type'] ?? null) === 'cancel_job' && $r['control']['job_id'] === $job->id);

    // Also allow that isn't host names is turned down.
    $this->actingAs($workspace->owner)->post($workspace->url().'/agents', [
        'prompt' => 'Again.', 'machine_id' => $machine->id, 'service' => 'docker:agent1', 'agent' => 'claude',
        'repo' => 'acme/shop', 'pull_request' => false, 'agents' => 1, 'allow_hosts' => 'http://x.example.com/path',
    ])->assertSessionHasErrors('prompt');
});

test('an agent run’s output is a console’s: hidden from people who don’t see the console', function () {
    [$workspace, $machine] = sandboxWorkspace();
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'agent_run', 'state' => 'succeeded',
        'command' => ['job' => ['type' => 'agent_run']], 'log' => ['the agent read .env'], 'result' => ['exit_code' => 0],
    ]);

    expect($job->toPageProps(false, true)['log'])->toBe([])
        ->and($job->toPageProps(true, true)['log'])->toBe(['the agent read .env']);
});
