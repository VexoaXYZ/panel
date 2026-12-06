<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\HostControl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

const HCR_CONTAINER = [
    'key' => 'docker:ptr000000001', 'name' => 'serveros-portainer-portainer-1', 'kind' => 'container', 'manager' => 'docker',
    'status' => 'running', 'ports' => [], 'origin' => 'created',
    'details' => ['managed' => 'true', 'compose_project' => 'serveros-portainer'],
];

/** @param  list<array<string, mixed>>  $services */
function hcrInventory(Machine $machine, array $services): void
{
    $machine->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => $services]])->save();
}

/**
 * The owner's Portainer (it mounts the Docker socket) and Postgres, deployed
 * with a full key, and a Member with a key that can't run commands.
 *
 * @return array{0: Workspace, 1: Machine, 2: DaemonJob, 3: DaemonJob, 4: User, 5: string}
 */
function hcrWorkspace(): array
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    Notification::fake();
    test()->withoutDefer();

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme', 'mcp_call_limit_override' => -1]);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '203.0.113.10']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => 'v0.2.0', 'facts' => ['docker_version' => '27.3.1']])->save();
    hcrInventory($machine, []);

    $jobs = [];
    foreach (['portainer' => ['domain' => 'portainer.example.com'], 'postgres' => []] as $template => $more) {
        $deployed = mcpCall($workspace, mcpKey($workspace), 'deploy_template', ['machine' => 'web-1', 'template' => $template, 'name' => $template, ...$more]);
        expect($deployed['error'])->toBeFalse($deployed['text']);
        $jobs[$template] = DaemonJob::query()->findOrFail($deployed['data']['jobId']);
        $jobs[$template]->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    }
    hcrInventory($machine, [HCR_CONTAINER]);

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    return [$workspace, $machine, $jobs['portainer'], $jobs['postgres'], $member, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE])];
}

function hcrQueued(Machine $machine): int
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('state', 'queued')->count();
}

test('a stack that mounts the Docker socket counts as controlling its machine, wherever the job came from', function () {
    [, , $portainer, $postgres] = hcrWorkspace();

    expect(HostControl::of($portainer->command['job']))->toBe(HostControl::DOCKER)
        ->and(HostControl::of($postgres->command['job']))->toBeNull()
        ->and(HostControl::of(['repo' => 'https://example.com/a/b.git', 'compose_file' => 'compose.yaml']))->toBe(HostControl::COMPOSE)
        ->and(HostControl::of(['repo' => 'https://example.com/a/b.git', 'dockerfile' => 'Dockerfile']))->toBeNull()
        ->and(HostControl::of(['files' => ['compose.yaml' => "services:\n  a:\n    privileged: true\n"]]))->toBe(HostControl::DOCKER)
        ->and(HostControl::of(['files' => ['compose.yaml' => "services:\n  a:\n    volumes:\n      - /run/containerd/containerd.sock:/c.sock\n"]]))->toBe(HostControl::DOCKER);
});

test('a key that can’t run commands can’t bring a removed Docker-socket stack back by retrying its deploy', function () {
    [$workspace, $machine, $portainer, , , $key] = hcrWorkspace();

    $removed = mcpCall($workspace, $key, 'remove_service', ['machine' => 'web-1', 'service' => HCR_CONTAINER['key'], 'confirm' => HCR_CONTAINER['name'], 'delete_data' => true]);
    expect($removed['error'])->toBeFalse($removed['text']);
    DaemonJob::query()->where('kind', 'service_remove')->update(['state' => 'succeeded']);
    hcrInventory($machine, []);

    $retried = mcpCall($workspace, $key, 'retry_job', ['job' => $portainer->id]);
    expect($retried['error'])->toBeTrue()
        ->and($retried['text'])->toContain('Run commands')
        ->and(hcrQueued($machine))->toBe(0);

    $again = mcpCall($workspace, $key, 'redeploy_app', ['machine' => 'web-1', 'app' => 'portainer']);
    expect($again['error'])->toBeTrue()
        ->and($again['text'])->toContain('Run commands')
        ->and(hcrQueued($machine))->toBe(0);

    $moved = mcpCall($workspace, $key, 'set_app_domain', ['machine' => 'web-1', 'app' => 'portainer', 'domain' => 'docker.example.com']);
    expect($moved['error'])->toBeTrue()
        ->and(hcrQueued($machine))->toBe(0);

    $api = $this->withHeader('Authorization', "Bearer {$key}")->postJson('/api/v1/tools/retry_job', ['job' => $portainer->id]);
    expect($api->json('error'))->not->toBeNull()
        ->and(hcrQueued($machine))->toBe(0);
});

test('the same key still retries a deploy that doesn’t control the machine', function () {
    [$workspace, $machine, , $postgres, , $key] = hcrWorkspace();

    $retried = mcpCall($workspace, $key, 'retry_job', ['job' => $postgres->id]);
    expect($retried['error'])->toBeFalse($retried['text'])
        ->and(hcrQueued($machine))->toBe(1);
});

test('a key allowed to run commands, and a member in the dashboard, still retry the stack', function () {
    [$workspace, $machine, $portainer, , $member] = hcrWorkspace();

    $retried = mcpCall($workspace, mcpKey($workspace), 'retry_job', ['job' => $portainer->id]);
    expect($retried['error'])->toBeFalse($retried['text'])
        ->and(hcrQueued($machine))->toBe(1);
    DaemonJob::query()->where('state', 'queued')->update(['state' => 'succeeded']);

    $this->actingAs($member)
        ->postJson($workspace->url()."/machines/{$machine->id}/jobs/{$portainer->id}/retry")
        ->assertAccepted();
    expect(hcrQueued($machine))->toBe(1);
});

test('an older version that ran a repository’s own Compose file can’t be rolled back to without Run commands', function () {
    [$workspace, $machine, , , , $key] = hcrWorkspace();
    $deploy = fn (array $job, string $commit) => DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'result' => [], 'finished_at' => now(),
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => $commit, 'files' => [], 'env' => [], 'domains' => [], 'port' => 3000, ...$job]],
    ]);
    $deploy(['compose_file' => 'compose.yaml', 'dockerfile' => null], str_repeat('a', 40))->forceFill(['created_at' => now()->subHour()])->save();
    $deploy(['compose_file' => null, 'dockerfile' => 'Dockerfile'], str_repeat('b', 40));

    $back = mcpCall($workspace, $key, 'rollback_app', ['machine' => 'web-1', 'app' => 'shop', 'commit' => str_repeat('a', 40), 'confirm' => 'shop']);
    expect($back['error'])->toBeTrue()
        ->and($back['text'])->toContain('Run commands')
        ->and(hcrQueued($machine))->toBe(0);
});
