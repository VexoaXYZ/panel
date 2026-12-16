<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Http\Controllers\ImportController;
use App\Jobs\ReadImport;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Activity\ActivityLine;
use App\Support\Audit\JobOutcomes;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppVersions;
use App\Support\Deploys\HostControl;
use App\Support\Domains\DomainResolver;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;
use App\Support\Projects\Placement;
use App\Support\Workflows\WorkflowEngine;
use App\Support\Workflows\WorkflowSteps;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/**
 * A machine running Dokploy's Traefik (adopted when its domains were
 * switched), and an import whose apps have moved and whose domains are
 * switched: an app with an https domain, a Compose app, and an app behind
 * basic auth.
 *
 * @param  list<array<string, mixed>>  $extra  more Dokploy services
 * @return array{0: Workspace, 1: Machine, 2: Import}
 */
function dokployHandoffImport(array $extra = [], bool $logins = true): array
{
    // Handing over is off unless a panel turns it on.
    config()->set('imports.dokploy.handoff', true);
    // A handoff comes after a switch, and some of these switch back or copy on purpose.
    config()->set('imports.dokploy.switch', true);
    config()->set('imports.dokploy.copy', true);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'proxy' => 'caddy', 'ip_address' => '203.0.113.10',
        'facts' => ['docker_version' => '28.5.0'],
        'inventory' => ['services' => [
            ['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true', 'restart_policy' => 'always']],
        ]],
    ])->save();
    // Every domain points at the machine, unless a test says otherwise.
    handoffDns();

    $compose = "services:\n  web:\n    image: nginx:1.27-alpine\n  cache:\n    image: redis:7\n";
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'env', 'name' => 'production']],
        'services' => [
            ['kind' => 'application', 'applicationId' => 'store', 'environmentId' => 'env', 'name' => 'storefront', 'appName' => 'shop-storefront-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
                'domains' => [['host' => 'shop.example.com', 'path' => '/', 'port' => 3000, 'https' => true]]],
            ['kind' => 'compose', 'composeId' => 'edge', 'environmentId' => 'env', 'name' => 'edge', 'appName' => 'shop-edge-1', 'sourceType' => 'raw', 'composeFile' => $compose,
                'domains' => [['host' => 'edge.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'serviceName' => 'web']]],
            ['kind' => 'application', 'applicationId' => 'admin', 'environmentId' => 'env', 'name' => 'admin', 'appName' => 'shop-admin-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
                'domains' => [['host' => 'admin.example.com', 'port' => 80, 'https' => false]],
                'security' => $logins ? [['username' => 'boss', 'password' => 'opensesame1']] : [['username' => 'boss']]],
            ...$extra,
        ],
    ]]);
    $import = Import::query()->forceCreate([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id,
        'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot,
        'switch_state' => 'switched', 'switched_at' => now(),
    ]);
    $deploys = [
        'application:store' => ['storefront', ['type' => 'deploy', 'service' => 'storefront', 'image' => 'nginx', 'port' => 3000, 'domains' => [], 'network' => 'dokploy-network', 'commit' => str_repeat('a', 40)]],
        'compose:edge' => ['edge', ['type' => 'deploy', 'service' => 'edge', 'repo' => '', 'files' => ['compose.yaml' => $compose], 'compose_file' => 'compose.yaml', 'domains' => [], 'port' => null, 'commit' => str_repeat('b', 40)]],
        'application:admin' => ['admin', ['type' => 'deploy', 'service' => 'admin', 'image' => 'nginx', 'port' => 80, 'domains' => [], 'commit' => str_repeat('c', 40)]],
    ];
    foreach ($deploys as $key => [$service, $spec]) {
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => $spec]]);
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => $key, 'service' => $service, 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);
    }

    return [$workspace, $machine, $import];
}

/**
 * Where each domain points, as DNS answers: the machine's address unless given.
 *
 * @param  array<string, list<string>>  $records
 */
function handoffDns(array $records = []): void
{
    app()->instance(DomainResolver::class, new class($records) extends DomainResolver
    {
        /** @param  array<string, list<string>>  $records */
        public function __construct(private array $records) {}

        public function addresses(string $domain): array
        {
            return $this->records[$domain] ?? ['203.0.113.10'];
        }
    });
}

/** @return list<array<string, mixed>> */
function dokployHandoffJobsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (GatewayRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter()->values()->all();
}

/** @param  array<string, mixed>  $result */
function finishHandoffJob(string $id, string $state, array $result = [], array $log = []): void
{
    $job = DaemonJob::query()->findOrFail($id);
    $job->forceFill(['state' => $state, 'finished_at' => now(), 'result' => $result, 'log' => $log])->save();
    app(DokployHandoff::class)->jobFinished($job);
}

/**
 * Traefik's whole answer, as the check prints it: its HTTP routers, then TCP and UDP ones, then where its HTTP routers send them,
 * then Dokploy's redirect to HTTPS (as Dokploy writes it unless given), then the TLS options its file settings define (none
 * unless given), then its certificate resolvers (Dokploy's own, over HTTP, unless given).
 */
function traefikAnswer(string $http, string $tcp = '[]', string $udp = '[]', ?string $services = null, ?string $resolvers = null, string $tlsoptions = '', ?string $middlewares = null): string
{
    $services ??= dokployServices();
    $resolvers ??= "resolver letsencrypt\nresolver letsencrypt http\n";
    $middlewares ??= dokployRedirect();

    return "http:\n{$http}\ntcp:\n{$tcp}\nudp:\n{$udp}\nservices:\n{$services}\nmiddlewares:\n{$middlewares}\ntlsoptions:\n{$tlsoptions}\nresolvers:\n{$resolvers}";
}

/**
 * Dokploy's redirect to HTTPS as Traefik's API says it, from the middlewares.yml Dokploy writes, with any of it changed,
 * spaced after each comma as the check prints it.
 *
 * @param  array<string, mixed>  $changed
 */
function dokployRedirect(array $changed = []): string
{
    return str_replace(',', ', ', (string) json_encode([
        'redirectScheme' => ['scheme' => 'https', 'permanent' => true], 'status' => 'enabled', 'usedBy' => ['shop-storefront-1-router-1@file'],
        'name' => 'redirect-to-https@file', 'provider' => 'file', 'type' => 'redirectscheme', ...$changed,
    ]));
}

/**
 * Where Dokploy's routes send the moved apps' domains: an app's file
 * services to http://<appName>:<port>, a Compose app's Docker service to
 * its container's address.
 *
 * @param  list<array<string, mixed>>  $also
 */
function dokployServices(array $also = []): string
{
    $file = fn (string $name, string $url) => ['name' => "{$name}@file", 'provider' => 'file', 'loadBalancer' => ['servers' => [['url' => $url]]]];

    return json_encode([
        $file('dokploy-service-app', 'http://dokploy:3000'),
        $file('shop-storefront-1-service-1', 'http://shop-storefront-1:3000'),
        $file('shop-storefront-1-service-2', 'http://shop-storefront-1:3000'),
        $file('shop-admin-1-service-1', 'http://shop-admin-1:80'),
        $file('shop-admin-1-service-2', 'http://shop-admin-1:80'),
        ['name' => 'shop-edge-1-3-web@docker', 'provider' => 'docker', 'loadBalancer' => ['servers' => [['url' => 'http://10.0.1.5:80']]]],
        ...$also,
    ]);
}

/**
 * What Traefik's API says it routes: Dokploy's routers for the moved apps,
 * its own page, ServerOS's switch routes, and its internal ones.
 *
 * @param  list<string>  $also  more hosts on a router of Dokploy's
 */
function dokployRouters(array $also = []): string
{
    $routers = [
        ['name' => 'acme-http@internal', 'provider' => 'internal', 'rule' => 'PathPrefix(`/.well-known/acme-challenge/`)'],
        ['name' => 'dokploy-router-app@file', 'service' => 'dokploy-service-app', 'provider' => 'file', 'using' => ['web', 'websecure'], 'rule' => 'Host(`dokploy.example.com`)'],
        ['name' => 'shop-storefront-1-router-websecure@file', 'service' => 'shop-storefront-1-service-1', 'provider' => 'file', 'using' => ['web', 'websecure'], 'rule' => 'Host(`shop.example.com`) && PathPrefix(`/`)'],
        ['name' => 'shop-admin-1-router@file', 'service' => 'shop-admin-1-service-1', 'provider' => 'file', 'using' => ['web', 'websecure'], 'rule' => 'Host(`admin.example.com`)'],
        ['name' => 'shop-edge-1-web-router@docker', 'service' => 'shop-edge-1-3-web', 'provider' => 'docker', 'using' => ['web'], 'rule' => 'Host(`edge.example.com`)'],
    ];
    foreach ($also as $host) {
        $routers[] = ['name' => 'other-router@swarm', 'service' => 'other-service', 'provider' => 'swarm', 'using' => ['websecure'], 'rule' => "Host(`{$host}`) || HostSNI(`tcp.{$host}`)"];
    }

    return json_encode($routers);
}

test('handing over asks Traefik what it serves, stops it, and puts each app’s domains on ServerOS’s proxy', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();

    // First Traefik is asked, in its container, for every router it has.
    $ask = collect(dokployHandoffJobsSent())->sole();
    expect($ask)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:tr1', 'command' => DokployHandoff::routersCommand()])
        ->and($import->fresh()->handoff_state)->toBe('checking');

    // It serves only the moved apps' domains (and its own page): Traefik is set not to restart, and stopped.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    $free = collect(dokployHandoffJobsSent())->last();
    $helper = Yaml::parse($free['files']['compose.yaml'])['services']['handoff'];
    $stop = DokployHandoff::stopCommand(DokployHandoff::fingerprint(traefikAnswer(dokployRouters())), 'always', 'caddy', "/marks/proxy-{$import->id}");
    expect($free)->toMatchArray(['type' => 'deploy', 'service' => "dokploy-handoff-{$import->id}", 'compose_file' => 'compose.yaml', 'port' => 47100])
        // The Docker CLI, pinned by digest: it runs privileged, so a tag that moves can't change what does.
        ->and($helper['image'])->toBe('docker:27-cli@sha256:851f91d241214e7c6db86513b270d58776379aacc5eb9c4a87e5b47115e3065c')
        // The Docker socket, and where each step leaves its mark on the machine, so it never runs twice.
        ->and($helper['volumes'])->toBe(['/var/run/docker.sock:/var/run/docker.sock', '/var/lib/serveros-dokploy-handoff:/marks'])
        // It says it's done on the machine's loopback, where the deploy's health check asks for as long as the stop may take.
        ->and($helper['network_mode'])->toBe('host')
        ->and(composeInterpolated($helper['command'][2]))->toBe(DokployHandoff::step($stop, 47100, 120, stepMark($helper), required: true))
        ->and($free['health'])->toMatchArray(['path' => '/', 'expected_status' => 200, 'start_period_secs' => 120, 'retries' => 1])
        // Only on the routes that were checked: their fingerprint, compared with Traefik's answer right before it stops.
        // First it notes how the machine's proxy is, for a hand back to put back, before anything changes it.
        ->and($stop)->toStartWith(DokployHandoff::noteProxy('caddy', "/marks/proxy-{$import->id}").' && [ "$(docker exec dokploy-traefik sh -c \''.DokployHandoff::routesCommand().'\'')
        ->and($stop)->toContain('= "'.DokployHandoff::fingerprint(traefikAnswer(dokployRouters())).'" ] || {')
        // And only while it restarts as it did when it was checked, which a hand back puts back.
        ->and($stop)->toContain('[ "$(docker inspect -f \'{{.HostConfig.RestartPolicy.Name}}\' dokploy-traefik)" = "always" ] || {')
        ->and($stop)->toEndWith('&& docker update --restart=no dokploy-traefik && docker stop -t 10 dokploy-traefik && [ "$(docker inspect -f \'{{.State.Running}}\' dokploy-traefik)" = false ]')
        ->and($import->fresh()->handoff_facts)->toBe(['restart' => 'always', 'dashboard' => ['dokploy.example.com']])
        // It asks systemd on the machine, through the machine's first process, as a hand back does.
        ->and($helper)->toMatchArray(['pid' => 'host', 'privileged' => true])
        // It holds no data: nothing to snapshot before it runs, or again.
        ->and($free['snapshot_before'])->toBeFalse()
        ->and($import->fresh()->handoff_state)->toBe('freeing');

    // Then one app is deployed again with its domains, which gets the proxy going.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $first = collect(dokployHandoffJobsSent())->slice(2)->values();
    expect($first->pluck('service')->all())->toBe(['storefront'])
        ->and($first[0])->toMatchArray(['domains' => ['shop.example.com'], 'https' => true, 'port' => 3000, 'image' => 'nginx', 'commit' => str_repeat('a', 40)])
        ->and(ImportItem::query()->where('handoff_state', 'waiting')->pluck('service')->all())->toBe(['edge', 'admin']);

    // Once it took them, the next goes, one at a time, as the proxy takes one change at a time.
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded', ['proxy_note' => null]);
    $deploys = collect(dokployHandoffJobsSent())->slice(3)->keyBy('service');
    expect($deploys->keys()->all())->toBe(['edge']);
    $edge = $deploys['edge'];
    $web = Yaml::parse($edge['files']['compose.yaml'])['services']['web'];
    expect($edge)->toMatchArray(['domains' => ['edge.example.com'], 'https' => false, 'port' => 20000])
        ->and($web['ports'])->toBe(['127.0.0.1:20000:80'])
        ->and($edge['commit'])->not->toBe(str_repeat('b', 40))
        ->and($import->fresh()->handoff_state)->toBe('routing');

    // Then the one behind basic auth, on a placeholder first.
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    $placeholder = collect(dokployHandoffJobsSent())->last();
    expect($placeholder['service'])->toBe('admin')
        ->and($placeholder['https'])->toBeFalse()
        // Not a name anyone could guess, since the app answers there without its login until it's set.
        ->and($placeholder['domains'])->toHaveCount(1)
        ->and($placeholder['domains'][0])->toMatch('/^admin-[0-9a-f]{16}\.serveros-handoff\.invalid$/')
        ->and($placeholder['domains'][0])->toBe(ImportItem::query()->where('service', 'admin')->sole()->handoff_host)
        ->and($import->fresh()->handoff_state)->toBe('routing');
    $items = ImportItem::query()->get()->keyBy('service');

    // The login goes in while only the placeholder reaches the app, then its domains.
    finishHandoffJob($items['admin']->handoff_job_id, 'succeeded');
    $lock = collect(dokployHandoffJobsSent())->last();
    expect($lock['type'])->toBe('site_options')
        ->and($lock['service'])->toBe('admin')
        ->and($lock['options']['basic_auth']['user'])->toBe('boss')
        ->and(password_verify('opensesame1', $lock['options']['basic_auth']['hash']))->toBeTrue()
        ->and($machine->fresh()->app_settings['admin']['site']['user'])->toBe('boss');

    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');
    $admin = collect(dokployHandoffJobsSent())->last();
    expect($admin)->toMatchArray(['type' => 'deploy', 'service' => 'admin', 'domains' => ['admin.example.com'], 'https' => false]);

    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');

    // Every app took its domains: each is asked for from the machine, over HTTPS where it had it, before it counts as handed over.
    $verify = collect(dokployHandoffJobsSent())->last();
    $helper = Yaml::parse($verify['files']['compose.yaml'])['services']['handoff'];
    expect($import->fresh()->handoff_state)->toBe('verifying')
        ->and($verify['service'])->toBe("dokploy-handoff-{$import->id}")
        ->and($helper['network_mode'])->toBe('host')
        ->and(composeInterpolated($helper['command'][2]))->toBe(DokployHandoff::step(DokployHandoff::verifyCommand([['https', 'shop.example.com'], ['http', 'edge.example.com'], ['http', 'admin.example.com']], 210), $verify['port'], 240, stepMark($helper)));

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect(Imports::present($import->fresh())['handoff'])->toMatchArray(['state' => 'handed', 'stale' => false])
        // Dokploy's own page goes offline with Traefik, and says where it's reached instead.
        ->and($import->fresh()->handoff_note)->toContain('Dokploy’s own page at dokploy.example.com goes offline with its Traefik. Reach it at http://203.0.113.10:3000')
        ->and($import->fresh()->handed_at)->not->toBeNull()
        ->and(ImportItem::query()->whereNotNull('handoff_state')->pluck('handoff_state')->unique()->all())->toBe(['routed'])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.handed')->sole()))->toContain('handed ports 80 and 443 to ServerOS for the import from https://dokploy.example.com');
});

test('a domain Traefik serves that no moved app has stops the handoff before anything changes', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters(['blog.example.com']))]);

    expect($import->fresh())->handoff_state->toBe('failed')
        ->and($import->fresh()->handoff_note)->toBe('Dokploy’s Traefik also serves blog.example.com, tcp.blog.example.com, which no moved app has, so nothing changed. Move them first.')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);

    // Once it's sorted, it can run again.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');
});

test('an app that doesn’t take its domains gives the ports back to Dokploy’s Traefik', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $items = ImportItem::query()->get()->keyBy('service');

    // The first app couldn't get the proxy going, so the rest aren't tried.
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded', ['proxy_note' => 'Port 80 is taken by docker-proxy. The reverse proxy was left as it is.']);

    $restore = collect(dokployHandoffJobsSent())->last();
    $helper = Yaml::parse($restore['files']['compose.yaml'])['services']['handoff'];
    expect($restore['service'])->toBe("dokploy-handoff-{$import->id}")
        ->and($helper)->toMatchArray(['pid' => 'host', 'privileged' => true])
        ->and(composeInterpolated($helper['command'][2]))->toBe(DokployHandoff::step(DokployHandoff::restoreCommand('caddy', 'always', "/marks/proxy-{$import->id}"), $restore['port'], 165, stepMark($helper)))
        ->and($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toContain('storefront: Port 80 is taken by docker-proxy. The reverse proxy was left as it is.')
        ->and($import->fresh()->handoff_note)->toContain('edge: Not tried: an app before it didn’t take its domains.')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->pluck('service')->all())->toBe(["dokploy-handoff-{$import->id}", 'storefront', "dokploy-handoff-{$import->id}"]);

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        // The one that took its domain goes back to having none on ServerOS, as before the handoff.
        ->and(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'deploy', 'service' => 'storefront', 'domains' => [], 'https' => false])
        ->and(ImportItem::query()->whereNotNull('handoff_state')->pluck('handoff_state', 'service')->all())->toBe(['storefront' => 'rejoining']);
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    expect(ImportItem::query()->whereNotNull('handoff_state')->count())->toBe(0);
});

test('an app behind basic auth whose placeholder the proxy didn’t take gets no login, and it all goes back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded');
    finishHandoffJob($items['edge']->fresh()->handoff_job_id, 'succeeded');

    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded', ['proxy_note' => 'could not install Caddy The reverse proxy was left as it is.']);

    expect(collect(dokployHandoffJobsSent())->where('type', 'site_options')->all())->toBe([])
        ->and($items['admin']->fresh()->handoff_note)->toBe('could not install Caddy The reverse proxy was left as it is.')
        ->and($import->fresh()->handoff_state)->toBe('restoring');
});

test('handing back stops ServerOS’s proxy and starts Traefik again', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();

    // While ServerOS's proxy has the ports, the switch and the data stay as they are, and it can't be discarded.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/switch", ['back' => true])
        ->assertSessionHasErrors(['import' => 'ServerOS’s proxy has ports 80 and 443. Hand them back to Dokploy’s Traefik first.']);
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertSessionHasErrors('import');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'ServerOS’s proxy has the ports already.']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(composeInterpolated(Yaml::parse(collect(dokployHandoffJobsSent())->sole()['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik')
        ->and($import->fresh()->handoff_state)->toBe('restoring');

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('Dokploy’s Traefik has ports 80 and 443 again.')
        ->and(Activity::query()->whereIn('action', ['import.handoff_back', 'import.handed_back'])->orderBy('id')->pluck('action')->all())->toBe(['import.handoff_back', 'import.handed_back']);

    // A hand back that doesn't run leaves it as it was, with the reason: Traefik is gone, so ServerOS's proxy was never stopped.
    $import->refresh()->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed', ['exit_code' => 1], ['Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.']);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.');
});

test('handing over needs the domains switched, every domain on a moved app, and plain domains', function () {
    [$workspace, $machine, $import] = dokployHandoffImport([
        ['kind' => 'application', 'applicationId' => 'blog', 'environmentId' => 'env', 'name' => 'blog', 'appName' => 'blog-1', 'sourceType' => 'docker', 'dockerImage' => 'ghost',
            'domains' => [['host' => 'blog.example.com', 'port' => 2368]]],
        ['kind' => 'application', 'applicationId' => 'api', 'environmentId' => 'env', 'name' => 'api', 'appName' => 'api-1', 'sourceType' => 'docker', 'dockerImage' => 'node',
            'domains' => [['host' => 'shop.example.com', 'path' => '/api', 'port' => 4000]]],
    ]);
    $api = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'api',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'api', 'port' => 4000]]]);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'application:api', 'service' => 'api', 'state' => ImportItem::DONE, 'daemon_job_id' => $api->id]);

    $import->forceFill(['switch_state' => 'reverted', 'switched_at' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'Switch the domains first, so each one has answered from ServerOS before Dokploy’s Traefik stops.']);

    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now()])->save();
    $errors = $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasErrors('import')->getSession()->get('errors')->get('import')[0];
    expect($errors)->toContain('blog hasn’t moved, and its domains would go offline with Dokploy’s Traefik. Move it first.')
        ->toContain('shop.example.com/api on api: ServerOS’s proxy serves whole domains, not paths.');

    $machine->forceFill(['proxy' => 'none'])->save();
    expect(app(DokployHandoff::class)->plan($import->fresh(), $machine->fresh())['problems'][0])->toBe('old-box is set to use no reverse proxy. Choose one for it first, and that one takes the ports.')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a basic auth login that wasn’t read yet has to be read first', function () {
    [$workspace, , $import] = dokployHandoffImport(logins: false);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'admin is behind basic auth in Dokploy, and its login wasn’t read yet. Read the import again first.']);
    expect(DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'P'], 'environments' => [['environmentId' => 'e', 'name' => 'production']],
        'services' => [['kind' => 'application', 'applicationId' => 'a', 'environmentId' => 'e', 'name' => 'a', 'appName' => 'a-1', 'security' => [['username' => 'boss', 'password' => 'pw'], ['password' => 'no user']]]],
    ]])['projects'][0]['environments'][0]['services'][0]['auth'])->toBe([['user' => 'boss', 'password' => 'pw']]);
});

test('Traefik’s routers are read from every provider but its own and ServerOS’s', function () {
    [, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);

    expect($handoff->unknownDomains($import, traefikAnswer(dokployRouters())))->toBe([])
        ->and($handoff->unknownDomains($import, "Connecting to 127.0.0.1:8080\n".traefikAnswer(dokployRouters(['Blog.Example.com']))))->toBe(['blog.example.com', 'tcp.blog.example.com'])
        // Only part of an answer isn't one: what's missing could stop with Traefik.
        ->and($handoff->unknownDomains($import, dokployRouters()))->toBeNull()
        ->and($handoff->unknownDomains($import, "http:\n".dokployRouters()."\ntcp:\n[]\nudp:\n"))->toBeNull()
        ->and($handoff->unknownDomains($import, "http:\n".dokployRouters()."\ntcp:\n[]"))->toBeNull()
        ->and($handoff->unknownDomains($import, 'wget: can’t connect to remote host'))->toBeNull();
});

test('a stuck handoff can be handed back, and only by an admin', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/handoff")->assertForbidden();

    // Its word never moved the handoff on, ten minutes ago.
    $this->travel(-10)->minutes();
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => "dokploy-handoff-{$import->id}", 'state' => 'failed', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy']]]);
    $import->forceFill(['handoff_state' => 'freeing', 'handoff_job_id' => $old->id])->save();
    $this->travelBack();

    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeTrue();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_job_id)->not->toBe($old->id);

    // The old job's word, coming late, changes nothing.
    finishHandoffJob($old->id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

test('an agent hands the ports over, and back, and its key needs to change things', function () {
    [$workspace, , $import] = dokployHandoffImport();

    $readOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ]), 'hand_over_import_ports', ['import' => $import->id]);
    expect($readOnly['error'])->toBeTrue();

    $key = mcpKey($workspace);
    $over = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($over['error'])->toBeFalse()
        ->and($over['data']['domains'])->toBe(['shop.example.com', 'edge.example.com', 'admin.example.com'])
        ->and($over['data']['import']['handoff']['state'])->toBe('checking')
        // How long the sites are down, and that Dokploy's own page goes offline with Traefik.
        ->and($over['data']['minutes'])->toBe(4)
        ->and($over['data']['warnings'])->toBe(['Dokploy’s own page at dokploy.example.com goes offline with its Traefik. Reach it at http://203.0.113.10:3000 while ServerOS’s proxy has the ports.', 'ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (1 under example.com). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.', 'If a step stalls, the panel hands the ports back by itself. That needs the panel running: while it’s down, nothing does, and Dokploy’s Traefik stays stopped until it’s back.'])
        ->and($over['text'])->not->toContain('opensesame1');

    // Back while Traefik is still being asked stops the check, which hadn't changed anything; then there's nothing to hand back.
    $back = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box', 'back' => true]);
    expect($back['error'])->toBeFalse()
        ->and($back['data']['import']['handoff']['state'])->toBe('restored');
    $back = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box', 'back' => true]);
    expect($back['error'])->toBeTrue()->and($back['text'])->toContain('nothing to hand back');
});

test('a handoff step can reach Docker on the machine, so it goes out only for whoever may run commands', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();

    // Acting for a workflow run or a connection that can't run commands, even the handoff's own restore is refused, with nothing sent.
    expect(fn () => HostControl::within(false, fn () => app(DokployHandoff::class)->back($import->fresh(), $workspace->owner)))
        ->toThrow(RuntimeException::class, 'can reach Docker on the machine, which is root access');
    expect(collect(dokployHandoffJobsSent())->all())->toBe([])
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();

    // An agent's key that may run commands hands back: the restore is a helper HostControl sees, sent as the key allows.
    $back = mcpCall($workspace, mcpKey($workspace), 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box', 'back' => true]);
    $restore = collect(dokployHandoffJobsSent())->sole();
    expect($back['error'])->toBeFalse()
        ->and($restore['service'])->toBe("dokploy-handoff-{$import->id}")
        ->and(HostControl::of($restore))->toBe(HostControl::DOCKER)
        ->and($import->fresh()->handoff_state)->toBe('restoring');

    // What follows the machine's word, through the daemon's gateway, is the panel's own work.
    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $import->fresh()->handoff_job_id, 'state' => 'succeeded', 'result' => ['exit_code' => 0]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    expect($import->fresh())->handoff_state->toBe('restored');

    // The handoff's flag doesn't get a step past a caller that can't control the machine either.
    expect(fn () => HostControl::within(false, fn () => app(DaemonJobQueue::class)->deployHandoffStep($machine, $workspace->owner, $restore)))
        ->toThrow(RuntimeException::class, 'can reach Docker on the machine, which is root access');
});

test('a hand back that fails after Traefik stopped can be tried again', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    // From here Traefik is stopped: the ports count as handed over until it has them back.
    expect($import->fresh()->handed_at)->not->toBeNull();

    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed', [], ['Error response from daemon: driver failed programming external connectivity']);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and(Imports::present($import->fresh())['handoff']['at'])->not->toBeNull();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull();
});

test('a hand back that can’t give Traefik the ports says why, in the script’s words', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    // The first app doesn't take its domains, so the ports go back to Traefik.
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_state)->toBe('restoring');

    // As the machine reports it: how the container exited, and what the script said last.
    $job = DaemonJob::query()->findOrFail($import->fresh()->handoff_job_id);
    $job->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['message' => 'serveros-dokploy-handoff-1-handoff-1 exited 1 after starting',
        'output_tail' => ['Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.']]])->save();
    app(DokployHandoff::class)->jobFinished($job);

    expect($import->fresh())->handoff_state->toBe('failed')
        ->handoff_note->toContain('Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.')
        ->handoff_note->not->toContain('exited 1 after starting');
});

test('handing over waits for an app’s own deploy, and one that lands after the handoff’s sends it all back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $own = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'edge',
        'state' => 'running', 'command' => ['job' => ['type' => 'deploy', 'service' => 'edge', 'repo' => '', 'files' => ['compose.yaml' => "services:\n  web:\n    image: nginx\n"], 'compose_file' => 'compose.yaml', 'domains' => []]]]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'edge is deploying. Wait for it to finish, then hand the ports over.']);
    // A push held back for its turn counts too.
    $own->forceFill(['state' => 'queued', 'held' => true])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'edge is deploying. Wait for it to finish, then hand the ports over.']);
    $own->forceFill(['state' => 'succeeded', 'held' => false, 'finished_at' => now()])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded');

    // Someone deploys storefront again meanwhile, without its domains, and it lands last.
    $this->travel(1)->seconds();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'storefront',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'storefront', 'image' => 'nginx', 'port' => 3000, 'domains' => []]]]);
    finishHandoffJob($items['edge']->fresh()->handoff_job_id, 'succeeded');
    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');
    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');
    finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');

    expect($items['storefront']->fresh())->handoff_state->toBe('failed')
        ->and($items['storefront']->fresh()->handoff_note)->toBe('Another deploy of storefront came after the handoff’s, without its domains.')
        ->and($import->fresh()->handoff_state)->toBe('restoring');
});

test('two Compose apps get a host port each', function () {
    $other = "services:\n  site:\n    image: nginx\n";
    [$workspace, $machine, $import] = dokployHandoffImport([
        ['kind' => 'compose', 'composeId' => 'docs', 'environmentId' => 'env', 'name' => 'docs', 'appName' => 'shop-docs-1', 'sourceType' => 'raw', 'composeFile' => $other,
            'domains' => [['host' => 'docs.example.com', 'path' => '/', 'port' => 80, 'https' => false, 'serviceName' => 'site']]],
    ]);
    $docs = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'docs',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'docs', 'repo' => '', 'files' => ['compose.yaml' => $other], 'compose_file' => 'compose.yaml', 'domains' => [], 'port' => null]]]);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'compose:docs', 'service' => 'docs', 'state' => ImportItem::DONE, 'daemon_job_id' => $docs->id]);

    $ports = collect(app(DokployHandoff::class)->plan($import->fresh(), $machine)['targets'])->mapWithKeys(fn (array $t) => [$t['name'] => $t['deploy']['port']]);
    expect($ports->only(['edge', 'docs'])->all())->toBe(['edge' => 20000, 'docs' => 20001]);
});

test('an import of only apps behind basic auth hands over without a switch, taking Traefik over first', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['state' => ImportItem::FAILED]);
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'] = array_values(array_filter($snapshot['projects'][0]['environments'][0]['services'], fn ($s) => $s['name'] === 'admin'));
    $import->forceFill(['snapshot' => $snapshot, 'switch_state' => null, 'switched_at' => null])->save();
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['restart_policy' => 'always']]]]])->save();

    // The page offers it: nothing switches, and there's an app to hand over.
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('switchable', 0)->where('handable', 1)->where('summary.switch', null));

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    expect(collect(dokployHandoffJobsSent())->sole())->toMatchArray(['type' => 'adopt', 'service' => 'docker:tr1']);

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'service_exec', 'command' => DokployHandoff::routersCommand()])
        ->and($import->fresh()->handoff_state)->toBe('checking');
});

test('a stuck stop taken over by a hand back that fails can still be handed back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    // Its word never moved the handoff on, ten minutes ago.
    $this->travel(-10)->minutes();
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => "dokploy-handoff-{$import->id}", 'state' => 'failed', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy']]]);
    $import->forceFill(['handoff_state' => 'freeing', 'handoff_job_id' => $old->id])->save();
    $this->travelBack();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    // Traefik may have stopped: it counts as handed over until it has the ports back.
    expect($import->fresh()->handed_at)->not->toBeNull();
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

test('a restore’s word, coming twice, is recorded once', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true]);
    $id = $import->fresh()->handoff_job_id;

    finishHandoffJob($id, 'succeeded');
    // A new handoff marks its apps before the old word comes again.
    ImportItem::query()->where('service', 'storefront')->update(['handoff_state' => 'waiting']);
    finishHandoffJob($id, 'succeeded');

    expect(Activity::query()->where('action', 'import.handed_back')->count())->toBe(1)
        ->and(ImportItem::query()->where('service', 'storefront')->sole()->handoff_state)->toBe('waiting');
});

test('an app that changed while Traefik was stopping gives the ports back instead of handing over', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    // edge was deployed again meanwhile, its web service now called frontend.
    $this->travel(1)->seconds();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'edge',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'edge', 'repo' => '', 'files' => ['compose.yaml' => "services:\n  frontend:\n    image: nginx\n"], 'compose_file' => 'compose.yaml', 'domains' => []]]]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');

    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe('edge’s Compose file has no web service to send its domains to.')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->pluck('service')->all())->toBe(["dokploy-handoff-{$import->id}", "dokploy-handoff-{$import->id}"]);
});

test('a hand back that can’t be sent says so', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    // The machine has gone offline.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response([], 404)]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'The daemon is offline. Reconnect it before deploying.']);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and(Activity::query()->where('action', 'import.handoff_back')->exists())->toBeFalse();
});

test('routers whose hosts can’t be read, and TCP routers, stop the handoff', function () {
    [, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    $http = json_decode(dokployRouters(), true);
    $http[] = ['name' => 'wild@file', 'provider' => 'file', 'entryPoints' => ['websecure'], 'rule' => 'HostRegexp(`^.+\.example\.com$`)'];
    $http[] = ['name' => 'path@docker', 'provider' => 'docker', 'entryPoints' => ['web'], 'rule' => 'PathPrefix(`/hooks`)'];
    $http[] = ['name' => 'api@internal', 'provider' => 'internal', 'entryPoints' => ['traefik'], 'rule' => 'PathPrefix(`/api`)'];
    $http[] = ['name' => 'metrics@file', 'provider' => 'file', 'entryPoints' => ['metrics'], 'rule' => 'PathPrefix(`/metrics`)'];
    // A moved host with a branch that reaches any host.
    $http[] = ['name' => 'hooks@file', 'provider' => 'file', 'entryPoints' => ['web'], 'rule' => 'Host(`shop.example.com`) || PathPrefix(`/hooks`)'];
    $http[] = ['name' => 'not@file', 'provider' => 'file', 'entryPoints' => ['web'], 'rule' => '!Host(`shop.example.com`)'];
    // A matcher's text inside a header's value isn't one.
    $http[] = ['name' => 'header@file', 'provider' => 'file', 'entryPoints' => ['web'], 'rule' => 'Header(`X-Filter`, "Host(`shop.example.com`)")'];
    // Hosts in either kind of quotes are read.
    $http[] = ['name' => 'shop-admin-1-quoted@file', 'service' => 'shop-admin-1-service-2', 'provider' => 'file', 'entryPoints' => ['web'], 'using' => ['web'], 'rule' => 'Host("admin.example.com")'];
    // Part of a moved domain may be another app's: ServerOS takes the whole domain.
    $http[] = ['name' => 'api@docker', 'provider' => 'docker', 'entryPoints' => ['websecure'], 'rule' => 'Host(`shop.example.com`) && PathPrefix(`/api`)'];
    $http[] = ['name' => 'get@file', 'provider' => 'file', 'entryPoints' => ['web'], 'rule' => 'Host(`shop.example.com`) && Method(`GET`)'];
    // A router naming no entry point is on every one, and one also on another stops there too.
    $http[] = ['name' => 'every@file', 'provider' => 'file', 'rule' => 'Host(`shop.example.com`)'];
    $http[] = ['name' => 'admin@file', 'provider' => 'file', 'entryPoints' => ['web', 'admin'], 'using' => ['web', 'admin'], 'rule' => 'Host(`shop.example.com`)'];
    // All of it, as some Dokploy versions write it, is fine.
    $http[] = ['name' => 'shop-storefront-1-root@file', 'service' => 'shop-storefront-1-service-2', 'provider' => 'file', 'entryPoints' => ['web'], 'using' => ['web'], 'rule' => '(Host(`shop.example.com`)) && PathPrefix(`/`)'];
    $tcp = [
        ['name' => 'db@file', 'provider' => 'file', 'entryPoints' => ['websecure'], 'rule' => 'HostSNI(`db.example.com`)'],
        // On a port of its own, it still stops with Traefik.
        ['name' => 'pg@file', 'provider' => 'file', 'entryPoints' => ['postgres'], 'rule' => 'HostSNI(`*`)'],
    ];
    $udp = [['name' => 'dns@docker', 'provider' => 'docker', 'entryPoints' => ['dns']]];

    expect($handoff->unknownDomains($import, "http:\n".json_encode($http)."\ntcp:\n".json_encode($tcp)."\nudp:\n".json_encode($udp)."\nservices:\n".dokployServices()))->toBe([
        'the TCP router db@file (HostSNI(`db.example.com`))',
        'the TCP router pg@file (HostSNI(`*`))',
        'the UDP router dns@docker ()',
        'the router wild@file (HostRegexp(`^.+\.example\.com$`))',
        'the router path@docker (PathPrefix(`/hooks`))',
        'the router metrics@file on metrics',
        'the router hooks@file (Host(`shop.example.com`) || PathPrefix(`/hooks`))',
        'the router not@file (!Host(`shop.example.com`))',
        'the router header@file (Header(`X-Filter`, "Host(`shop.example.com`)"))',
        'the router api@docker (Host(`shop.example.com`) && PathPrefix(`/api`))',
        'the router get@file (Host(`shop.example.com`) && Method(`GET`))',
        'the router every@file (on every entry point)',
        'the router admin@file on admin',
    ])
        ->and($handoff->unknownDomains($import, "http:\n".dokployRouters()."\ntcp:\n[]\nudp:\n[]\nservices:\n".dokployServices()))->toBe([])
        ->and($handoff->unknownDomains($import, "http:\n".dokployRouters()."\ntcp:\nwget: server returned error"))->toBeNull();
});

test('a switch back and a handoff starting at the same moment don’t both go ahead', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $seen = Import::query()->findOrFail($import->id);

    // The handoff claims first: the switch back, having read the import before, finds nothing to claim.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'checking']);
    expect(fn () => app(DokploySwitch::class)->back($seen, $workspace->owner))->toThrow(RuntimeException::class)
        ->and($import->fresh()->switch_state)->toBe('switched');

    // The switch back claims first: the handoff, having read the import before (switched, nothing handed), finds nothing to claim.
    Import::query()->whereKey($import->id)->update(['handoff_state' => null, 'switch_state' => 'switched']);
    $before = Import::query()->findOrFail($import->id);
    Import::query()->whereKey($import->id)->update(['switch_state' => 'reverting']);
    expect(fn () => app(DokployHandoff::class)->start($before, $workspace->owner))->toThrow(RuntimeException::class, 'It’s handing the ports over already, or the domains are switching. Wait for it to finish.')
        ->and($import->fresh()->handoff_state)->toBeNull()
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('Traefik’s answer, coming through the daemon’s gateway, moves the handoff on', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $import->fresh()->handoff_job_id, 'state' => 'succeeded', 'log' => ['http:', dokployRouters(), 'tcp:', '[]', 'udp:', '[]', 'services:', dokployServices(), 'middlewares:', dokployRedirect(), 'tlsoptions:', 'resolvers:', 'resolver letsencrypt', 'resolver letsencrypt http'], 'result' => ['exit_code' => 0]]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect($import->fresh()->handoff_state)->toBe('freeing');
});

test('a request to Traefik that fails fails the check, so Traefik isn’t stopped', function () {
    $dir = sys_get_temp_dir().'/routers-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    // Traefik answers for HTTP and UDP routers, and the TCP request fails.
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\ncase \"\$*\" in *tcp*) echo 'wget: server returned error: HTTP/1.1 500' >&2; exit 1;; esac\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -O ] && out=\"\$2\"; shift; done\necho '[]' > \"\$out\"\n");
    chmod("{$dir}/bin/wget", 0755);
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' sh -c '.escapeshellarg(DokployHandoff::routersCommand()).' 2>&1', $out, $code);
    exec('rm -rf '.escapeshellarg($dir));

    expect($code)->not->toBe(0)
        ->and(implode("\n", $out))->not->toContain('udp:');

    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => $code], $out);
    expect($import->fresh()->handoff_state)->toBe('failed')
        ->and($import->fresh()->handoff_note)->toStartWith('Couldn’t ask Dokploy’s Traefik which domains it serves:')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);
});

test('the page says what stops the handoff, such as a login that wasn’t read yet', function () {
    [$workspace, , $import] = dokployHandoffImport(logins: false);

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('handoffProblems', ['admin is behind basic auth in Dokploy, and its login wasn’t read yet. Read the import again first.']));
});

test('a stuck check, taken over by a hand back, changes nothing on the machine', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $old = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $import->machine_id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:tr1', 'state' => 'failed', 'finished_at' => now(), 'command' => ['job' => ['type' => 'service_exec']]]);
    $this->travel(-10)->minutes();
    $import->forceFill(['handoff_state' => 'checking', 'handoff_job_id' => $old->id])->save();
    $this->travelBack();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();

    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('Stopped before anything changed: Dokploy’s Traefik kept the ports.')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a check stopped by Hand back while its job is being sent stays stopped, and the job’s answer changes nothing', function (bool $managed, string $cancelOn) {
    [$workspace, $machine, $import] = dokployHandoffImport();
    if (! $managed) {
        $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['restart_policy' => 'always']]]]])->save();
    }
    // Hand back lands once the job is recorded and on its way to the machine, before the handoff links it.
    $cancelled = false;
    DaemonJob::created(function (DaemonJob $job) use (&$cancelled, $cancelOn, $import, $workspace) {
        if (! $cancelled && $job->kind === $cancelOn) {
            $cancelled = true;
            expect(app(DokployHandoff::class)->back(Import::query()->findOrFail($import->id), $workspace->owner))->toBe('cancelled');
        }
    });

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    if (! $managed && $cancelOn === 'service_exec') {
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    }
    $job = DaemonJob::query()->where('kind', $cancelOn)->sole();
    expect($cancelled)->toBeTrue()
        ->and($import->fresh())->handoff_state->toBe('restored')->handoff_job_id->toBeNull()->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('Stopped before anything changed: Dokploy’s Traefik kept the ports.');

    // Its answer comes afterwards: nothing follows it, and Traefik isn't stopped.
    $sent = count(dokployHandoffJobsSent());
    $cancelOn === 'adopt'
        ? finishHandoffJob($job->id, 'succeeded')
        : finishHandoffJob($job->id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('restored')->handoff_job_id->toBeNull()->handed_at->toBeNull()
        ->and(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->not->toContain('deploy');
})->with([
    'asking Traefik' => [true, 'service_exec'],
    'taking Traefik over' => [false, 'adopt'],
    'asking Traefik once taken over' => [false, 'service_exec'],
]);

test('an app that changes after taking its domains sends it all back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded');
    finishHandoffJob($items['edge']->fresh()->handoff_job_id, 'succeeded');
    expect($items['edge']->fresh()->handoff_state)->toBe('routed');

    // edge is deployed again outside the handoff, its web service now called frontend.
    $this->travel(1)->seconds();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'edge',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'edge', 'repo' => '', 'files' => ['compose.yaml' => "services:\n  frontend:\n    image: nginx\n"], 'compose_file' => 'compose.yaml', 'domains' => []]]]);
    foreach (range(1, 3) as $step) {
        finishHandoffJob($items['admin']->fresh()->handoff_job_id, 'succeeded');
    }

    expect($items['edge']->fresh()->handoff_state)->toBe('failed')
        ->and($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toContain('edge’s Compose file has no web service to send its domains to.');
});

test('another import’s switch routes, and a moved domain sent to another app, stop the handoff', function () {
    [, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    $http = json_decode(dokployRouters(), true);
    // This import's own switch route is fine; another import's is checked like any.
    $http[] = ['name' => "serveros-import-{$import->id}-1-web@file", 'provider' => 'file', 'using' => ['web'], 'rule' => 'Host(`shop.example.com`)', 'service' => "serveros-import-{$import->id}-1"];
    $http[] = ['name' => 'serveros-import-999-1-web@file', 'provider' => 'file', 'using' => ['web'], 'rule' => 'Host(`blog.example.com`)', 'service' => 'serveros-import-999-1'];
    // A router of another app, ahead of the moved one's, for a moved domain.
    $http[] = ['name' => 'old-shop-9-router@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'old-shop-9-service', 'priority' => 999];
    // One that doesn't say where it sends it.
    $http[] = ['name' => 'shop-storefront-1-router-3@file', 'provider' => 'file', 'using' => ['web'], 'rule' => 'Host(`shop.example.com`)'];
    // Named after the moved app, but sending it to the other one.
    $http[] = ['name' => 'shop-storefront-1-router-2@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'old-shop-9-service', 'priority' => 999];

    expect($handoff->unknownDomains($import, traefikAnswer(json_encode($http))))->toBe([
        'blog.example.com',
        'the router old-shop-9-router@file, sending shop.example.com to another app',
        'the router shop-storefront-1-router-3@file, sending shop.example.com to another app',
        'the router shop-storefront-1-router-2@file, sending shop.example.com to another app',
    ]);
});

test('a router of an app whose name starts with a moved app’s isn’t the moved app’s', function () {
    // Another Dokploy app, named after storefront and more, that didn't move and has no domain of its own.
    [, , $import] = dokployHandoffImport([
        ['kind' => 'application', 'applicationId' => 'legacy', 'environmentId' => 'env', 'name' => 'legacy', 'appName' => 'shop-storefront-1-legacy', 'sourceType' => 'docker', 'dockerImage' => 'nginx', 'domains' => []],
    ]);
    $http = json_decode(dokployRouters(), true);
    $http[] = ['name' => 'shop-storefront-1-legacy-router-1@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'shop-storefront-1-legacy-service-1', 'priority' => 999];

    expect(app(DokployHandoff::class)->unknownDomains($import, traefikAnswer(json_encode($http))))
        ->toBe(['the router shop-storefront-1-legacy-router-1@file, sending shop.example.com to another app']);
});

test('the stop counts as sent before it is, and not when it can’t be', function () {
    // What the import says at the moment the stop goes out.
    $seen = null;
    [$workspace, , $import] = dokployHandoffImport();
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use (&$seen) {
        $job = json_decode($request->body(), true)['command']['job'] ?? [];
        if (($job['service'] ?? '') !== '' && str_starts_with($job['service'], 'dokploy-handoff-')) {
            $seen = Import::query()->sole()->only(['handoff_state', 'handed_at']);
        }

        return Http::response(['queued' => true], 202);
    }]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($seen['handoff_state'])->toBe('freeing')
        ->and($seen['handed_at'])->not->toBeNull();

    // The gateway's answer is an error: it may still have taken the stop, so it stays counted as handed over, and Hand back runs.
    $import->refresh()->forceFill(['handoff_state' => 'failed', 'handed_at' => null, 'handoff_job_id' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response([], 404)]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('The daemon is offline. Reconnect it before deploying.');
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

test('a stop sent after a hand back took the handoff over is undone', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    // While the stop is on its way, a hand back takes the handoff over and finishes.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($import) {
        $job = json_decode($request->body(), true)['command']['job'] ?? [];
        // The stop: the one step that compares Traefik's routes first.
        if (str_contains((string) ($job['files']['compose.yaml'] ?? ''), 'sha256sum')) {
            Import::query()->whereKey($import->id)->update(['handoff_state' => 'restored', 'handed_at' => null, 'updated_at' => now()->addMinute()]);
        }

        return Http::response(['queued' => true], 202);
    }]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    $helpers = collect(dokployHandoffJobsSent())->where('type', 'deploy')->map(fn ($job) => composeInterpolated(Yaml::parse($job['files']['compose.yaml'])['services']['handoff']['command'][2]))->values();
    expect($helpers->all())->toHaveCount(2)
        ->and($helpers[0])->toContain('docker stop')
        ->and($helpers[1])->toContain('docker start dokploy-traefik')
        ->and($import->fresh())->handoff_state->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe('A stop of Dokploy’s Traefik went out after the handoff was taken over, so it’s been started again.');
});

test('a stop that’s no longer this request’s isn’t sent', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'freeing', 'handoff_job_id' => null, 'handed_at' => now(), 'handoff_attempt' => 'first'])->save();
    $stale = Import::query()->findOrFail($import->id);
    $free = new ReflectionMethod(DokployHandoff::class, 'free');
    // A hand back took it over meanwhile.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'restoring', 'handoff_attempt' => 'restore', 'updated_at' => now()->addMinute()]);
    $free->invoke(app(DokployHandoff::class), $stale, $workspace->owner, 'checked', 'first');
    // And a new handoff is freeing again: still not the stalled request's.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'freeing', 'handoff_attempt' => 'second']);
    $free->invoke(app(DokployHandoff::class), $stale, $workspace->owner, 'checked', 'first');

    expect(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a stop that goes out while a hand back is restoring is undone after it', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    // While the stop is on its way, a hand back takes over, and its restore is out already.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($import) {
        $job = json_decode($request->body(), true)['command']['job'] ?? [];
        // The stop: the one step that compares Traefik's routes first.
        if (str_contains((string) ($job['files']['compose.yaml'] ?? ''), 'sha256sum')) {
            Import::query()->whereKey($import->id)->update(['handoff_state' => 'restoring', 'handoff_job_id' => (string) Str::uuid(), 'updated_at' => now()->addMinute()]);
        }

        return Http::response(['queued' => true], 202);
    }]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    $sent = collect(dokployHandoffJobsSent())->where('type', 'deploy')->values();
    expect($sent)->toHaveCount(2)
        ->and(composeInterpolated(Yaml::parse($sent[1]['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik');
    // The restore that follows is this one, sent after the stop.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull();
});

test('a handoff’s one-off step can’t be retried on its own', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $helper = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => "dokploy-handoff-{$import->id}", 'state' => 'failed', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => "dokploy-handoff-{$import->id}", 'repo' => '', 'files' => ['compose.yaml' => 'services: {}'], 'compose_file' => 'compose.yaml']]]);

    $this->actingAs($workspace->owner)->postJson($workspace->url().'/machines/'.$machine->id.'/jobs/'.$helper->id.'/retry')
        ->assertStatus(422)->assertJson(['error' => 'This step belongs to a Dokploy import’s handoff. Use Hand over ports or Hand back on the import instead.']);
    expect(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a restore the machine can’t take ends failed with Hand back still open', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    // The stop fails, and the daemon now reports a version too old for the restore.
    $machine->forceFill(['daemon_version' => '0.1.1-pre.10'])->save();
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');

    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_job_id)->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('daemon is too old to hand the ports over');
});

test('stopping a stuck check is logged as that, not as a hand back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->travel(-10)->minutes();
    $import->forceFill(['handoff_state' => 'checking', 'handoff_job_id' => null])->save();
    $this->travelBack();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(Activity::query()->whereIn('action', ['import.handoff_back', 'import.handoff_cancel'])->pluck('action')->all())->toBe(['import.handoff_cancel'])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.handoff_cancel')->sole()))->toContain('stopped a check of Dokploy’s Traefik that hadn’t changed anything');
});

test('a service named like a moved app’s, from an app an export left out, isn’t the moved app’s', function () {
    [, , $import] = dokployHandoffImport();
    $http = json_decode(dokployRouters(), true);
    // shop-storefront-1-legacy isn't in this import at all.
    $http[] = ['name' => 'shop-storefront-1-legacy-router-1@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'shop-storefront-1-legacy-service-1'];

    expect(app(DokployHandoff::class)->unknownDomains($import, traefikAnswer(json_encode($http))))
        ->toBe(['the router shop-storefront-1-legacy-router-1@file, sending shop.example.com to another app']);
});

test('an app’s route counts only when Traefik sends it to that app', function () {
    [, , $import] = dokployHandoffImport();
    $http = json_decode(dokployRouters(), true);
    // Named as storefront's, but its servers are another app's.
    $http[] = ['name' => 'shop-storefront-1-router-9@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'shop-storefront-1-service-9'];
    // A file service named in the Compose pattern, from an app the export left out.
    $http[] = ['name' => 'shop-storefront-1-2-legacy-router-1@file', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`shop.example.com`)', 'service' => 'shop-storefront-1-2-legacy-service-1'];
    $services = dokployServices([
        ['name' => 'shop-storefront-1-service-9@file', 'provider' => 'file', 'loadBalancer' => ['servers' => [['url' => 'http://old-shop:3000']]]],
        ['name' => 'shop-storefront-1-2-legacy-service-1@file', 'provider' => 'file', 'loadBalancer' => ['servers' => [['url' => 'http://shop-storefront-1-2-legacy:80']]]],
    ]);

    expect(app(DokployHandoff::class)->unknownDomains($import, traefikAnswer(json_encode($http), services: $services)))->toBe([
        'the router shop-storefront-1-router-9@file, sending shop.example.com to another app',
        'the router shop-storefront-1-2-legacy-router-1@file, sending shop.example.com to another app',
    ])
        // Without Traefik's services, nothing can be shown, and the answer isn't one.
        ->and(app(DokployHandoff::class)->unknownDomains($import, "http:\n".dokployRouters()."\ntcp:\n[]\nudp:\n[]"))->toBeNull();
});

test('a restore whose answer comes late doesn’t take a newer restore’s place', function () {
    [$workspace, , $import] = dokployHandoffImport();
    // A newer restore is the one the import follows.
    $import->forceFill(['handoff_state' => 'restoring', 'handoff_job_id' => 'newer-restore', 'handed_at' => now()])->save();

    (new ReflectionMethod(DokployHandoff::class, 'restore'))->invoke(app(DokployHandoff::class), $import, $workspace->owner, null);

    expect($import->fresh()->handoff_job_id)->toBe('newer-restore')
        ->and($import->fresh()->handoff_state)->toBe('restoring');
});

test('an agent can’t retry a handoff’s one-off step either', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $helper = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => "dokploy-handoff-{$import->id}", 'state' => 'failed', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => "dokploy-handoff-{$import->id}", 'repo' => '', 'files' => ['compose.yaml' => 'services: {}'], 'compose_file' => 'compose.yaml']]]);

    $retry = mcpCall($workspace, mcpKey($workspace), 'retry_job', ['job' => $helper->id]);
    expect($retry['error'])->toBeTrue()
        ->and($retry['text'])->toContain('This step belongs to a Dokploy import’s handoff.')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('Traefik’s answer reaches the panel whole, though its servers’ addresses look like they carry a password', function () {
    // The daemon masks "://host:…@", and compact JSON from a server's URL to the next "@file" reads as one.
    $dir = sys_get_temp_dir().'/answer-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    $services = '[{"loadBalancer":{"servers":[{"url":"http://dokploy:3000"}]},"name":"dokploy-service-app@file","provider":"file"}]';
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\ncase \"\$*\" in *services*) body='{$services}';; *) body='[]';; esac\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -O ] && out=\"\$2\"; shift; done\nprintf '%s' \"\$body\" > \"\$out\"\n");
    chmod("{$dir}/bin/wget", 0755);
    $command = str_replace('/tmp/serveros-traefik.json', "{$dir}/answer.json", DokployHandoff::routersCommand());
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);
    exec('rm -rf '.escapeshellarg($dir));

    $answer = implode("\n", $out);
    expect($code)->toBe(0);
    // As the daemon's pattern would mask it: nothing between "://dokploy:" and "@file" without a space.
    expect(preg_match('/[a-z][a-z0-9+.\-]*:\/\/[^:\/\s]+:[^@\s]+@/i', $answer))->toBe(0)
        ->and(preg_match('/[a-z][a-z0-9+.\-]*:\/\/[^:\/\s]+:[^@\s]+@/i', $services))->toBe(1);
    [, , $import] = dokployHandoffImport();
    expect(app(DokployHandoff::class)->unknownDomains($import, $answer))->toBe([]);
});

/**
 * Runs the hand back's script against a stand-in Docker, nsenter (systemctl
 * on the machine), netstat, wget, nc and sleep, which write down what
 * they're asked.
 *
 * @param  'gone'|'down'|'startfail'|'held'|'serving'|'ok'  $mode  how Traefik's container fares: gone, never running, not
 *                                                                 starting, running while the proxy still holds 443, running
 *                                                                 while the proxy's unit is still active, or holding the ports
 * @return array{code: int, output: string, calls: list<string>}
 */
/** What Compose leaves of a command: $$ becomes $, and any other $name or ${name} its value, empty here. */
function composeInterpolated(string $command): string
{
    return (string) preg_replace_callback('/\$\$|\$\{[^}]*\}|\$[A-Za-z_][A-Za-z0-9_]*/', fn (array $m) => $m[0] === '$$' ? '$' : '', $command);
}

/**
 * The mark a step's container leaves on the machine: its step, and a token of its own.
 *
 * @param  array<string, mixed>  $helper  the step's service in its Compose file
 */
function stepMark(array $helper): string
{
    preg_match('#/marks/((?:stop|verify|restore)-[0-9a-f]{32}) \]#', (string) $helper['command'][2], $m);

    return $m[1] ?? '';
}

/**
 * @param  list<array{labels: list<string>, alias: string}>  $reach
 * @param  string|null  $was  what the stop noted of the proxy before the handoff, or null when it noted nothing
 */
function runRestoreScript(string $mode, string $restart = 'always', bool $unit = true, bool $active = false, bool $enables = true, array $reach = [], ?string $was = 'disabled inactive'): array
{
    $dir = sys_get_temp_dir().'/restore-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    if ($was !== null) {
        file_put_contents("{$dir}/was", $was."\n");
    }
    $bins = [
        'docker' => <<<'SH'
            #!/bin/sh
            echo "docker $*" >> "$CALLS"
            case "$1" in
              inspect) [ "$MODE" = gone ] && exit 1
                # flaps: runs when first asked, and has stopped by the next time.
                [ "$2" = -f ] && { [ "$MODE" = down ] || { [ "$MODE" = flaps ] && [ -e "$CALLS.up" ]; } && echo false || { touch "$CALLS.up"; echo true; }; }; exit 0;;
              start) [ "$MODE" = startfail ] && exit 1; exit 0;;
              ps) echo c1; echo c2; exit 0;;
              network) [ "$7" = c2 ] && exit 1; exit 0;;
            esac
            exit 0
            SH,
        'nsenter' => <<<'SH'
            #!/bin/sh
            echo "nsenter $*" >> "$CALLS"
            case "$*" in *is-active*) { [ "$MODE" = serving ] || [ "$ACTIVE" = 1 ]; } && exit 0; exit 3;; *" cat "*) [ "$UNIT" = 1 ] || exit 1;; *enable*) [ "$ENABLES" = 1 ] || exit 1;; esac
            exit 0
            SH,
        'netstat' => <<<'SH'
            #!/bin/sh
            echo "tcp 0 0 0.0.0.0:80 0.0.0.0:* LISTEN 812/docker-proxy"
            [ "$MODE" = held ] && echo "tcp 0 0 :::443 :::* LISTEN 901/caddy" || echo "tcp 0 0 0.0.0.0:443 0.0.0.0:* LISTEN 813/docker-proxy"
            exit 0
            SH,
        'wget' => "#!/bin/sh\necho 'wget: server returned error: HTTP/1.1 404 Not Found' >&2\nexit 1\n",
        'nc' => "#!/bin/sh\nexit 0\n",
        'sleep' => "#!/bin/sh\necho \"sleep \$*\" >> \"\$CALLS\"\n",
    ];
    foreach ($bins as $bin => $script) {
        file_put_contents("{$dir}/bin/{$bin}", $script);
        chmod("{$dir}/bin/{$bin}", 0755);
    }
    touch("{$dir}/calls");
    // As the machine's shell gets it: through the Compose file the step is deployed with.
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' CALLS='.escapeshellarg("{$dir}/calls").' MODE='.escapeshellarg($mode).' UNIT='.($unit ? '1' : '0').' ACTIVE='.($active ? '1' : '0').' ENABLES='.($enables ? '1' : '0')
        .' sh -c '.escapeshellarg(composeInterpolated(DokployHandoff::composeCommand(DokployHandoff::restoreCommand('caddy', $restart, "{$dir}/was", $reach)))).' 2>&1', $out, $code);
    $calls = array_values(array_filter(explode("\n", (string) file_get_contents("{$dir}/calls"))));
    exec('rm -rf '.escapeshellarg($dir));

    return ['code' => $code, 'output' => implode("\n", $out), 'calls' => $calls];
}

test('a hand back leaves the ports with ServerOS’s proxy when Traefik can’t take them', function () {
    $enable = 'nsenter -t 1 -m -u -i -n -p systemctl enable --now caddy';
    $disable = 'nsenter -t 1 -m -u -i -n -p systemctl disable --now caddy';

    // Traefik's container is gone: the proxy isn't touched.
    $gone = runRestoreScript('gone');
    expect($gone['code'])->toBe(1)
        ->and($gone['output'])->toBe('Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.')
        ->and($gone['calls'])->toBe(['docker inspect dokploy-traefik', 'nsenter -t 1 -m -u -i -n -p systemctl is-active --quiet caddy']);

    // It doesn't start, starts and stops again, or runs while the proxy still has a port or still runs: the proxy is started
    // again, and Traefik kept from coming back on its own.
    foreach (['down', 'startfail', 'held', 'serving', 'flaps'] as $mode) {
        $down = runRestoreScript($mode);
        expect($down['code'])->toBe(1)
            ->and($down['output'])->toBe("Dokploy’s Traefik didn’t start, or didn’t get the ports, so ServerOS’s proxy has them again.\nserveros-handoff: settled")
            ->and($down['calls'][1])->toBe($disable)
            ->and($down['calls'])->toContain('docker update --restart=no dokploy-traefik')
            ->and(array_slice($down['calls'], -1))->toBe([$enable]);
    }
    // Not at once: it's given half a minute to take the ports.
    expect(collect(runRestoreScript('held')['calls'])->filter(fn (string $call) => $call === 'sleep 2')->count())->toBe(15);
    // It had them when first asked, and not five seconds later: it doesn't stay up, so it isn't waited on again.
    $flaps = runRestoreScript('flaps');
    expect(array_slice($flaps['calls'], 4, 5))->toBe(['docker inspect -f {{.State.Running}} dokploy-traefik', 'nsenter -t 1 -m -u -i -n -p systemctl is-active --quiet caddy', 'sleep 5', 'docker inspect -f {{.State.Running}} dokploy-traefik', 'nsenter -t 1 -m -u -i -n -p systemctl cat caddy'])
        ->and($flaps['calls'])->not->toContain('sleep 2');

    // With no proxy installed to take them, Traefik isn't stopped again: nothing would be left on the ports.
    $none = runRestoreScript('down', unit: false);
    expect($none['code'])->toBe(1)
        ->and($none['output'])->toBe('ServerOS’s proxy isn’t on this machine, so Dokploy’s Traefik was left running. Check its domains answer.')
        ->and($none['calls'])->not->toContain('docker update --restart=no dokploy-traefik')
        ->and($none['calls'])->not->toContain('docker stop -t 10 dokploy-traefik')
        ->and($none['calls'])->not->toContain($enable);

    // It runs, has the ports, and still does five seconds later: the proxy stays stopped, and Traefik restarts as it did
    // before the handoff.
    $ok = runRestoreScript('ok', 'unless-stopped');
    expect($ok['code'])->toBe(0)
        ->and($ok['output'])->toBe('')
        ->and($ok['calls'])->toBe(['docker inspect dokploy-traefik', $disable, 'docker update --restart=unless-stopped dokploy-traefik', 'docker start dokploy-traefik',
            'docker inspect -f {{.State.Running}} dokploy-traefik', 'nsenter -t 1 -m -u -i -n -p systemctl is-active --quiet caddy', 'sleep 5',
            'docker inspect -f {{.State.Running}} dokploy-traefik', 'nsenter -t 1 -m -u -i -n -p systemctl is-active --quiet caddy']);
});

test('a hand back puts the switched apps’ containers back on Traefik’s network, under its routes’ names, before Traefik starts', function () {
    $run = runRestoreScript('ok', reach: [
        ['labels' => ['com.serveros.app=storefront'], 'alias' => 'storefront'],
        ['labels' => ['com.docker.compose.project=serveros-edge', 'com.docker.compose.service=web'], 'alias' => 'serveros-7-edge-web'],
    ]);

    // One already on it, or gone meanwhile (c2 here), doesn't stop the rest, nor the ports going back.
    expect($run['code'])->toBe(0)
        ->and($run['output'])->toBe('')
        ->and(array_slice($run['calls'], 0, 8))->toBe([
            'docker inspect dokploy-traefik',
            'docker ps -q --filter label=com.serveros.app=storefront',
            'docker network connect --alias storefront dokploy-network c1',
            'docker network connect --alias storefront dokploy-network c2',
            'docker ps -q --filter label=com.docker.compose.project=serveros-edge --filter label=com.docker.compose.service=web',
            'docker network connect --alias serveros-7-edge-web dokploy-network c1',
            'docker network connect --alias serveros-7-edge-web dokploy-network c2',
            'nsenter -t 1 -m -u -i -n -p systemctl disable --now caddy',
        ])
        ->and($run['calls'])->toContain('docker start dokploy-traefik');

    // Traefik's container gone: nothing is put on its network.
    expect(runRestoreScript('gone', reach: [['labels' => ['com.serveros.app=storefront'], 'alias' => 'storefront']])['calls'])->not->toContain('docker ps -q --filter label=com.serveros.app=storefront');
});
test('a hand back that didn’t finish says last whether something serves the ports all the same', function () {
    $settled = "\nserveros-handoff: settled";

    // Traefik is gone: only while the proxy still runs.
    expect(runRestoreScript('gone')['output'])->not->toContain('settled')
        ->and(runRestoreScript('gone', active: true)['output'])->toEndWith($settled);
    // Traefik didn't take them: once the proxy has started again, not when it doesn't.
    expect(runRestoreScript('down')['output'])->toEndWith($settled)
        ->and(runRestoreScript('down', enables: false)['output'])->not->toContain('settled');
    // No proxy to take them: while Traefik runs.
    expect(runRestoreScript('down', unit: false)['output'])->not->toContain('settled')
        ->and(runRestoreScript('held', unit: false)['output'])->toEndWith($settled);
});

test('another write to the import while the stop is sent doesn’t leave the stop unfollowed', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    // A move records moved_at while the stop is on its way.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($import) {
        $job = json_decode($request->body(), true)['command']['job'] ?? [];
        if (str_contains((string) ($job['files']['compose.yaml'] ?? ''), 'sha256sum')) {
            Import::query()->whereKey($import->id)->update(['moved_at' => now(), 'updated_at' => now()->addMinute()]);
        }

        return Http::response(['queued' => true], 202);
    }]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    $stop = DaemonJob::query()->where('service', "dokploy-handoff-{$import->id}")->sole();
    expect($import->fresh())->handoff_state->toBe('freeing')->handoff_job_id->toBe($stop->id);

    finishHandoffJob($stop->id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('routing');
});

test('the placeholder an app behind basic auth waits on can’t be guessed, and stays the same', function () {
    [, , $import] = dokployHandoffImport();
    $placeholder = new ReflectionMethod(DokployHandoff::class, 'placeholder');
    $handoff = app(DokployHandoff::class);
    $items = ImportItem::query()->get()->keyBy('service');

    $admin = $placeholder->invoke($handoff, $items['admin']);
    expect($admin)->toMatch('/^admin-[0-9a-f]{16}\.serveros-handoff\.invalid$/')
        ->and($placeholder->invoke($handoff, ImportItem::query()->findOrFail($items['admin']->id)))->toBe($admin)
        ->and($placeholder->invoke($handoff, $items['storefront']))->toStartWith('storefront-')->not->toBe($admin);
});

test('logins set for two apps at the same moment both stay in the machine’s settings', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    // While admin's login is on its way, another app's is written.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($machine) {
        if ((json_decode($request->body(), true)['command']['job']['type'] ?? null) === 'site_options') {
            $other = Machine::query()->findOrFail($machine->id);
            $other->forceFill(['app_settings' => [...($other->app_settings ?? []), 'blog' => ['site' => ['user' => 'editor']]]])->save();
        }

        return Http::response(['queued' => true], 202);
    }]);

    finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');

    expect($machine->fresh()->app_settings['blog']['site']['user'])->toBe('editor')
        ->and($machine->fresh()->app_settings['admin']['site']['user'])->toBe('boss');
});

test('only one app waiting for the proxy is sent, though two apps release them at the same moment', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    // While the next app is being sent, another request releases the rest too.
    $again = true;
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($import, $workspace, &$again) {
        if ((json_decode($request->body(), true)['command']['job']['service'] ?? null) === 'edge' && $again) {
            $again = false;
            (new ReflectionMethod(DokployHandoff::class, 'release'))->invoke(app(DokployHandoff::class), Import::query()->findOrFail($import->id), $workspace->owner);
        }

        return Http::response(['queued' => true], 202);
    }]);

    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');

    $deploys = collect(dokployHandoffJobsSent())->where('type', 'deploy')->countBy('service');
    expect($again)->toBeFalse()
        ->and($deploys->only(['edge', 'admin'])->all())->toBe(['edge' => 1])
        ->and(ImportItem::query()->whereIn('service', ['edge', 'admin'])->pluck('handoff_state', 'service')->all())->toBe(['edge' => 'routing', 'admin' => 'waiting']);
});

test('a workflow can’t redeploy a handoff’s one-off step', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $workspace->forceFill(['plan' => Plan::Pro, 'trial_ends_at' => null])->save();
    $service = "dokploy-handoff-{$import->id}";
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => $service, 'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => $service, 'repo' => '', 'files' => ['compose.yaml' => 'services: {}'], 'compose_file' => 'compose.yaml']]]);
    $graph = WorkflowSteps::clean(['nodes' => [
        ['id' => 't', 'kind' => 'trigger', 'x' => 0, 'y' => 0, 'title' => '', 'description' => '', 'rules' => ['event' => 'manual']],
        ['id' => 'd', 'kind' => 'redeploy', 'x' => 0, 'y' => 200, 'title' => '', 'description' => '', 'rules' => ['machine_id' => $machine->id, 'service' => $service]],
    ], 'edges' => [['id' => 'e', 'source' => 't', 'port' => 'out', 'target' => 'd']]]);
    $workflow = $workspace->workflows()->create(['name' => 'Again', 'graph' => $graph, 'enabled' => true, 'run_as' => $workspace->owner_id, 'trigger' => 'manual']);

    $run = app(WorkflowEngine::class)->start($workflow, 'manual', 'Run by hand', [], $workspace->owner);

    expect($run->steps['d']['state'])->toBe('failed')
        ->and($run->steps['d']['message'])->toBe('This step belongs to a Dokploy import’s handoff. Use Hand over ports or Hand back on the import instead.')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a handoff’s one-off step can’t be rolled back to, or deployed any way but by the handoff', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $service = "dokploy-handoff-{$import->id}";
    // The stop, then a restore: rolling back to the stop would stop Traefik with nothing behind it.
    $spec = fn (string $what) => ['type' => 'deploy', 'service' => $service, 'repo' => '', 'files' => ['compose.yaml' => "services: {handoff: {image: docker:27-cli, command: [sh, -c, {$what}]}}"], 'compose_file' => 'compose.yaml', 'commit' => sha1($what)];
    foreach (['stop', 'restore'] as $i => $what) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'trigger' => DokployHandoff::STEP_TRIGGER, 'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => $spec($what)], 'created_at' => now()->subMinutes(5 - $i)]);
    }

    // Nothing offers it: no versions, and no retry.
    expect(AppVersions::for($machine, $service))->toBe([])
        ->and(DaemonJob::query()->where('service', $service)->get()->contains(fn (DaemonJob $job) => $job->isRetryable()))->toBeFalse();
    // Asked for anyway, on the page, it's refused.
    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/apps/{$service}/rollback", ['commit' => sha1('stop'), 'confirm' => $service])
        ->assertStatus(409)->assertJson(['error' => 'This step belongs to a Dokploy import’s handoff. Use Hand over ports or Hand back on the import instead.']);
    // And any other way into a deploy is refused too.
    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, $spec('stop')))
        ->toThrow(RuntimeException::class, 'This step belongs to a Dokploy import’s handoff.')
        ->and(fn () => app(DaemonJobQueue::class)->queue($machine, $workspace->owner, 'deploy', $spec('stop'), $service))
        ->toThrow(RuntimeException::class, 'This step belongs to a Dokploy import’s handoff.')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);

    // The handoff itself still sends its steps.
    $job = app(DaemonJobQueue::class)->deployHandoffStep($machine, $workspace->owner, $spec('stop'));
    expect(collect(dokployHandoffJobsSent())->sole()['service'])->toBe($service)
        ->and($job->command['job']['snapshot_before'])->toBeFalse()
        // And only that one: the next deploy is refused again.
        ->and(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, $spec('stop')))->toThrow(RuntimeException::class);
});

test('routers named like Dokploy’s or ServerOS’s own, from another provider, are checked like any', function () {
    [, , $import] = dokployHandoffImport();
    $http = json_decode(dokployRouters(), true);
    $http[] = ['name' => 'dokploy-router-app-secure@file', 'service' => 'dokploy-service-app', 'provider' => 'file', 'using' => ['websecure'], 'rule' => 'Host(`dokploy.example.com`)'];
    $http[] = ['name' => 'dokploy-router-app-blog@docker', 'service' => 'blog', 'provider' => 'docker', 'using' => ['web'], 'rule' => 'Host(`blog.example.com`)'];
    $http[] = ['name' => 'dokploy-router-app@docker', 'service' => 'blog', 'provider' => 'docker', 'using' => ['web'], 'rule' => 'Host(`wiki.example.com`)'];
    $http[] = ['name' => "serveros-import-{$import->id}-1-web@docker", 'service' => 'blog', 'provider' => 'docker', 'using' => ['web'], 'rule' => 'Host(`docs.example.com`)'];

    expect(app(DokployHandoff::class)->unknownDomains($import, traefikAnswer(json_encode($http))))
        ->toBe(['blog.example.com', 'wiki.example.com', 'docs.example.com']);
});

test('handing the ports over takes managing machines, on the page and for an agent', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $settings = $workspace->customRoles()->create(['name' => 'Settings', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member', 'custom_role_id' => $settings->id]);
    expect($workspace->allows($member, WorkspacePermission::ManageSettings))->toBeTrue()
        ->and($workspace->allows($member, WorkspacePermission::ManageMachines))->toBeFalse();

    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/handoff")->assertForbidden();
    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertForbidden();

    // An agent's key has to be allowed to run commands.
    $write = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'hand_over_import_ports', ['import' => $import->id]);
    expect($write['error'])->toBeTrue()->and($write['text'])->toContain('can’t run commands');
    // And its person has to manage machines.
    $member->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $theirs = mcpCall($workspace, mcpKey($workspace, $member), 'hand_over_import_ports', ['import' => $import->id]);
    expect($theirs['error'])->toBeTrue()->and($theirs['text'])->toContain('doesn’t allow that')
        ->and($import->fresh()->handoff_state)->toBeNull()
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a machine moved to another workspace gets nothing, handing over or back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);
    expect($import->fresh()->handoff_state)->toBeNull();

    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);
    // Left as it was, to hand back once the machine is sorted out.
    expect($import->fresh())->handoff_state->toBe('handed')->handed_at->not->toBeNull()
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([])
        ->and(DaemonJob::query()->where('service', "dokploy-handoff-{$import->id}")->exists())->toBeFalse();
});

test('an offline machine gets nothing, handing over or back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'old-box is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.']);
    expect($import->fresh()->handoff_state)->toBeNull();

    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'old-box is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.']);
    expect($import->fresh())->handoff_state->toBe('handed')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);

    // An agent is refused the same way.
    $back = mcpCall($workspace, mcpKey($workspace), 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box', 'back' => true]);
    expect($back['error'])->toBeTrue()->and($back['text'])->toContain('old-box is offline')
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a stuck check can be stopped while the machine is offline, since nothing runs on it', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->travel(-10)->minutes();
    $import->forceFill(['handoff_state' => 'checking', 'handoff_job_id' => null])->save();
    $this->travelBack();
    $machine->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([]);
});

test('a machine that leaves the workspace partway fails the handoff without sending more, with Hand back open', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    // Traefik's answer comes after it left: the stop isn't sent.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')
        ->and($import->fresh()->handoff_note)->toBe('old-box isn’t in this workspace any more. Choose another machine to move it to.')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);
});

test('a machine that leaves the workspace once Traefik stopped fails the handoff, and no app is sent', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    // Traefik may be stopped, so it's left for a person to hand back, not settled on its own.
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('old-box isn’t in this workspace any more. Choose another machine to move it to.')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->pluck('service')->all())->toBe(["dokploy-handoff-{$import->id}"]);
});

test('apps waiting for the proxy aren’t sent to a machine that has left the workspace', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    expect(ImportItem::query()->whereIn('service', ['edge', 'admin'])->pluck('handoff_note', 'service')->all())
        ->toBe(['edge' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.', 'admin' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.'])
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->pluck('service')->all())->toBe(["dokploy-handoff-{$import->id}", 'storefront'])
        // Nor can the restore be: it ends failed, for a person to hand back.
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();
});

test('a handoff whose job the machine never answers counts as stuck once the job’s time is up', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse();

    $this->travel(8)->minutes();
    // Still within the check's time: it may yet answer.
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse();

    $this->travel(5)->minutes();
    // The machine kept reporting in meanwhile; only this job went quiet.
    Machine::query()->whereKey($machine->id)->update(['last_seen_at' => now()]);
    expect(DaemonJob::query()->findOrFail($import->fresh()->handoff_job_id)->state)->toBe('queued')
        ->and(Imports::present($import->fresh())['handoff']['stale'])->toBeTrue();
    // So the page stops waiting on it, and it can be stopped.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restored');
});

test('an app behind basic auth gets no login, nor its domains, on a machine that has left the workspace', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    $sent = count(dokployHandoffJobsSent());
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
    expect(ImportItem::query()->where('service', 'admin')->sole())->handoff_state->toBe('failed')
        ->handoff_note->toBe('old-box isn’t in this workspace any more. Choose another machine to move it to.')
        ->and(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and($machine->fresh()->app_settings['admin']['site'] ?? null)->toBeNull();
});

/** Hands over up to the point Traefik is stopped and the apps are on their way. */
function handoffStopped(Workspace $workspace, Import $import, ?string $answer = null): void
{
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [$answer ?? traefikAnswer(dokployRouters())]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
}

/** Hands over until every app has its domains, and each domain is being asked for. */
function handoffVerifying(Workspace $workspace, Import $import): void
{
    handoffStopped($workspace, $import);
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    // The placeholder, the login, then its domains.
    foreach (range(1, 3) as $step) {
        finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
    }
    expect($import->fresh()->handoff_state)->toBe('verifying');
}

test('every HTTPS domain has to point at the machine, and not at Cloudflare’s proxy, before anything stops', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $url = $workspace->url()."/imports/{$import->id}/handoff";

    foreach ([
        [[], 'shop.example.com has no DNS record, so ServerOS’s proxy can’t get its certificate. Point it at 203.0.113.10 first.'],
        [['104.16.12.5'], 'shop.example.com goes through Cloudflare’s proxy, so ServerOS’s proxy can’t get its certificate over ports 80 and 443. Set it to DNS only in Cloudflare, pointing at 203.0.113.10, first.'],
        [['203.0.113.10', '2001:db8::9'], 'shop.example.com points at 2001:db8::9, not at old-box (203.0.113.10), so ServerOS’s proxy can’t get its certificate. Point it at 203.0.113.10 first.'],
    ] as [$found, $why]) {
        handoffDns(['shop.example.com' => $found]);
        $this->actingAs($workspace->owner)->post($url)->assertSessionHasErrors(['import' => $why]);
        expect($import->fresh()->handoff_state)->toBeNull()
            ->and(dokployHandoffJobsSent())->toBe([]);
    }

    // A domain on plain HTTP gets no certificate, so it may point anywhere; one at another of the machine's addresses is fine.
    handoffDns(['edge.example.com' => ['198.51.100.9'], 'admin.example.com' => ['198.51.100.9'], 'shop.example.com' => ['2001:db8::10']]);
    $machine = $import->machine;
    $machine->forceFill(['facts' => [...$machine->facts, 'interfaces' => [['name' => 'eth0', 'addresses' => ['203.0.113.10/24', '2001:db8::10/64']]]]])->save();
    $this->actingAs($workspace->owner)->post($url)->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');
});

test('a certificate Traefik doesn’t get over ports 80 and 443 stops the handoff before anything changes', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    // The storefront's router, with its certificate as Traefik gets it.
    $answer = function (array $tls, ?string $resolvers = null) {
        $routers = json_decode(dokployRouters(), true);
        $routers[2]['tls'] = $tls;

        return traefikAnswer(json_encode($routers), resolvers: $resolvers);
    };

    // Let's Encrypt over HTTP, as Dokploy sets it up: ServerOS's proxy gets one the same way.
    expect($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt']))['problems'])->toBe([])
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'tlsonly'], "resolver tlsonly\nresolver tlsonly tls\n"))['problems'])->toBe([])
        // A DNS challenge, a wildcard, one Traefik was given, or a resolver it can't tell about.
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'cloudflare'], "resolver letsencrypt\nresolver letsencrypt http\nresolver cloudflare\nresolver cloudflare dns\n")))
        ->toBe(['problems' => ['shop.example.com: Traefik gets its certificate with a DNS challenge (cloudflare). ServerOS’s proxy gets its own over ports 80 and 443 instead. Switch it to Let’s Encrypt over HTTP in Dokploy, then hand over again.'], 'dashboard' => ['dokploy.example.com']])
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt', 'domains' => [['main' => 'example.com', 'sans' => ['*.example.com']]]]))['problems'])
        ->toBe(['shop.example.com: Traefik serves a wildcard certificate for it, which needs a DNS challenge. ServerOS’s proxy gets one certificate per domain over ports 80 and 443 instead. Give it a certificate of its own in Dokploy (Let’s Encrypt), then hand over again.'])
        ->and($handoff->traefikProblems($import, $answer([]))['problems'])
        ->toBe(['shop.example.com: Traefik serves a certificate it was given, not one it gets itself. ServerOS’s proxy gets its own from Let’s Encrypt over ports 80 and 443. Switch it to Let’s Encrypt in Dokploy, then hand over again.'])
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt'], ''))['problems'])
        ->toBe(['shop.example.com: couldn’t tell how Traefik gets its certificate (letsencrypt), so it can’t be shown ServerOS’s proxy would get one the same way.'])
        // An answer without its resolvers isn't all of it.
        ->and($handoff->traefikProblems($import, "http:\n".dokployRouters()."\ntcp:\n[]\nudp:\n[]\nservices:\n".dokployServices()))->toBeNull();

    // On the machine: Traefik isn't stopped.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [$answer(['certResolver' => 'cloudflare'], "resolver cloudflare\nresolver cloudflare dns\n")]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe("Nothing changed: ServerOS’s proxy wouldn’t serve these as Dokploy’s Traefik does.\nshop.example.com: Traefik gets its certificate with a DNS challenge (cloudflare). ServerOS’s proxy gets its own over ports 80 and 443 instead. Switch it to Let’s Encrypt over HTTP in Dokploy, then hand over again.")
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);
});

test('Traefik’s resolvers are read from its settings, without what they’re set up with', function () {
    [, , $import] = dokployHandoffImport();
    $dir = sys_get_temp_dir().'/resolvers-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    file_put_contents("{$dir}/traefik.yml", "entryPoints:\n  web:\n    address: :80\ncertificatesResolvers:\n  letsencrypt:\n    acme:\n      email: me@example.com\n      storage: /etc/dokploy/traefik/dynamic/acme.json\n      httpChallenge:\n        entryPoint: web\n  cloudflare:\n    acme:\n      email: me@example.com\n      dnsChallenge:\n        provider: cloudflare\n        resolvers:\n          - 1.1.1.1:53\nproviders:\n  file:\n    directory: /etc/dokploy/traefik/dynamic\n");
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nprintf '[]' > /tmp/serveros-traefik.json\n");
    chmod("{$dir}/bin/wget", 0755);
    $command = str_replace('/etc/traefik/traefik.yml', "{$dir}/traefik.yml", DokployHandoff::routersCommand());
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);
    exec('rm -rf '.escapeshellarg($dir));
    $output = implode("\n", $out);

    // Only the resolvers' names and how each gets certificates: no email, no DNS provider, nothing of acme.json.
    expect($code)->toBe(0)
        ->and(substr($output, (int) strpos($output, 'resolvers:')))->toBe("resolvers:\nresolver letsencrypt\nresolver letsencrypt http\nresolver cloudflare\nresolver cloudflare dns")
        ->and($output)->not->toContain('me@example.com')->not->toContain('provider: cloudflare');
    // As the job's log brings it back: every line without its leading spaces, which is where YAML's nesting was.
    $logged = implode("\n", array_map('trim', $out));
    $resolvers = substr($logged, strlen('resolvers:') + (int) strpos($logged, 'resolvers:'));
    $routers = json_decode(dokployRouters(), true);
    $routers[2]['tls'] = ['certResolver' => 'cloudflare'];
    expect(app(DokployHandoff::class)->traefikProblems($import, traefikAnswer(json_encode($routers), resolvers: $resolvers))['problems'])
        ->toHaveCount(1)->each->toContain('DNS challenge (cloudflare)');
    // Dokploy's own, Let's Encrypt over HTTP, is one ServerOS's proxy gets the same way.
    $routers[2]['tls'] = ['certResolver' => 'letsencrypt'];
    expect(app(DokployHandoff::class)->traefikProblems($import, traefikAnswer(json_encode($routers), resolvers: $resolvers))['problems'])->toBe([]);
});

test('a middleware ServerOS’s proxy wouldn’t carry over stops the handoff, but the HTTPS redirect and a carried-over login don’t', function () {
    [, , $import] = dokployHandoffImport();
    $with = function (array $middlewares) {
        $routers = json_decode(dokployRouters(), true);
        foreach ($middlewares as $i => $list) {
            $routers[$i]['middlewares'] = $list;
        }

        return traefikAnswer(json_encode($routers));
    };

    expect(app(DokployHandoff::class)->traefikProblems($import, $with([2 => ['redirect-to-https@file'], 3 => ['auth-shop-admin-1@file']]))['problems'])->toBe([])
        ->and(app(DokployHandoff::class)->traefikProblems($import, $with([2 => ['fwd-shop-storefront-1-1-errors@file', 'fwd-shop-storefront-1-1@file'], 3 => ['ip-allow@docker'], 4 => ['auth-shop-edge-1@file']]))['problems'])->toBe([
            'shop.example.com: the router shop-storefront-1-router-websecure@file uses fwd-shop-storefront-1-1-errors@file, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
            'shop.example.com: the router shop-storefront-1-router-websecure@file uses fwd-shop-storefront-1-1@file, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
            'admin.example.com: the router shop-admin-1-router@file uses ip-allow@docker, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
            // A login only counts as carried over for the app whose login ServerOS has.
            'edge.example.com: the router shop-edge-1-web-router@docker uses auth-shop-edge-1@file, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
        ]);
});

test('only Dokploy’s own redirect to HTTPS, as Dokploy writes it, is left to ServerOS’s proxy: one named so by another provider, or changed, stops the handoff', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    $routers = json_decode(dokployRouters(), true);
    $routers[2]['middlewares'] = ['redirect-to-https@file'];
    $problems = function (?string $redirect = null) use ($handoff, $import, &$routers) {
        return $handoff->traefikProblems($import, traefikAnswer(json_encode($routers), middlewares: $redirect))['problems'];
    };

    // Dokploy's own, in its file settings, redirecting to https as Dokploy writes it.
    expect($problems())->toBe([])
        ->and($problems(dokployRedirect(['redirectScheme' => ['scheme' => 'https']])))->toBe([]);

    // The same name from a container's labels may be anything (an IP allow list, a sign-in): it isn't Dokploy's.
    $routers[4]['middlewares'] = ['redirect-to-https@docker'];
    expect($problems())->toBe([
        'edge.example.com: the router shop-edge-1-web-router@docker uses redirect-to-https@docker, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
    ]);
    $routers[4]['middlewares'] = [];

    // Dokploy's, changed in Traefik's settings to do something else, or not there at all.
    $changed = 'shop.example.com: the router shop-storefront-1-router-websecure@file uses redirect-to-https@file, which Traefik’s settings have changed from Dokploy’s redirect to HTTPS. ServerOS’s proxy wouldn’t carry that over, so the app could be left open or answer differently. Put it back in Dokploy, or take it off, then hand over again.';
    $allowList = str_replace(',', ', ', (string) json_encode(['ipAllowList' => ['sourceRange' => ['10.0.0.0/8']], 'status' => 'enabled', 'name' => 'redirect-to-https@file', 'provider' => 'file', 'type' => 'ipallowlist']));
    expect($problems($allowList))->toBe([$changed])
        ->and($problems(dokployRedirect(['redirectScheme' => ['scheme' => 'https', 'port' => '8443']])))->toBe([$changed])
        ->and($problems(dokployRedirect(['redirectScheme' => ['scheme' => 'http']])))->toBe([$changed])
        ->and($problems(dokployRedirect(['ipAllowList' => ['sourceRange' => ['10.0.0.0/8']]])))->toBe([$changed])
        ->and($problems('{}'))->toBe([$changed]);

    // An answer without it, or with something else there, isn't all of it.
    $answer = traefikAnswer(json_encode($routers));
    expect($handoff->traefikProblems($import, (string) preg_replace('/^middlewares:\n.*\n/m', '', $answer)))->toBeNull()
        ->and($handoff->traefikProblems($import, traefikAnswer(json_encode($routers), middlewares: 'wget: server returned error')))->toBeNull();

    // On the machine: Traefik isn't stopped, and nothing is deployed.
    $routers[4]['middlewares'] = ['redirect-to-https@docker'];
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(json_encode($routers))]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('uses redirect-to-https@docker')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);
});

test('a login is carried over only from Dokploy’s file settings: a container’s middleware named like one stops the handoff', function () {
    [, , $import] = dokployHandoffImport();
    $routers = json_decode(dokployRouters(), true);
    $routers[3]['middlewares'] = ['auth-shop-admin-1@docker'];

    expect(app(DokployHandoff::class)->traefikProblems($import, traefikAnswer(json_encode($routers)))['problems'])->toBe([
        'admin.example.com: the router shop-admin-1-router@file uses auth-shop-admin-1@docker, which ServerOS’s proxy wouldn’t carry over, so the app could be left open or answer differently. Take it off in Dokploy, then hand over again.',
    ]);
});

test('the check reads Dokploy’s redirect to HTTPS from Traefik by its name alone, and says {} when Traefik has none', function () {
    [, , $import] = dokployHandoffImport();
    $dir = sys_get_temp_dir().'/redirect-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    mkdir("{$dir}/dynamic", 0777, true);
    $routers = json_decode(dokployRouters(), true);
    $routers[2]['middlewares'] = ['redirect-to-https@file'];
    file_put_contents("{$dir}/routers.json", json_encode($routers));
    file_put_contents("{$dir}/services.json", dokployServices());
    file_put_contents("{$dir}/redirect.json", str_replace(', ', ',', dokployRedirect()));
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nfor a; do url=\"\$a\"; done\necho \"\$url\" >> {$dir}/asked\ncase \"\$url\" in\n  */api/http/routers*) cat {$dir}/routers.json ;;\n  */api/http/services*) cat {$dir}/services.json ;;\n  */api/http/middlewares/*) [ -f {$dir}/redirect.json ] || exit 1; cat {$dir}/redirect.json ;;\n  *) printf '[]' ;;\nesac > /tmp/serveros-traefik.json\n");
    chmod("{$dir}/bin/wget", 0755);
    $command = str_replace('/etc/dokploy/traefik/dynamic', "{$dir}/dynamic", DokployHandoff::routersCommand());
    $run = function () use ($dir, $command) {
        exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);

        return [$code, implode("\n", array_map('trim', $out))];
    };

    [$code, $output] = $run();
    $asked = file("{$dir}/asked", FILE_IGNORE_NEW_LINES);
    expect($code)->toBe(0)
        ->and($asked)->toContain('http://127.0.0.1:8080/api/http/middlewares/redirect-to-https@file')
        ->and(collect($asked)->filter(fn (string $url) => str_contains($url, 'middlewares'))->count())->toBe(1)
        ->and(app(DokployHandoff::class)->traefikProblems($import, $output)['problems'])->toBe([]);

    // Traefik has none of that name: the check still finishes, and the router using it stops the handoff.
    unlink("{$dir}/redirect.json");
    [$code, $output] = $run();
    exec('rm -rf '.escapeshellarg($dir));
    expect($code)->toBe(0)
        ->and(app(DokployHandoff::class)->traefikProblems($import, $output)['problems'])->toHaveCount(1)->each->toContain('which Traefik’s settings have changed from Dokploy’s redirect to HTTPS');
});

test('what only fails once Traefik has stopped is checked before: logins the daemon refuses, and redirects', function () {
    $problems = function (array $admin) {
        [, $machine, $import] = dokployHandoffImport([
            ['kind' => 'application', 'applicationId' => 'blog', 'environmentId' => 'env', 'name' => 'blog', 'appName' => 'shop-blog-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
                'domains' => [['host' => 'blog.example.com', 'port' => 80, 'https' => false]], ...$admin],
        ]);
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $import->user_id, 'kind' => 'deploy', 'service' => 'blog',
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'blog', 'image' => 'nginx', 'port' => 80, 'domains' => [], 'commit' => str_repeat('d', 40)]]]);
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'application:blog', 'service' => 'blog', 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);

        return app(DokployHandoff::class)->plan($import, $machine)['problems'];
    };

    expect($problems(['security' => [['username' => 'the boss', 'password' => 'opensesame1']]]))
        ->toBe(['blog’s basic auth username in Dokploy has characters ServerOS’s proxy doesn’t take: letters, digits and . _ - @, up to 64. Change it in Dokploy and read it again.'])
        ->and($problems(['security' => [['username' => str_repeat('b', 65), 'password' => 'opensesame1']]]))->toHaveCount(1)
        ->and($problems(['security' => [['username' => 'boss.o_k-1@example', 'password' => str_repeat('p', 72)]]]))->toBe([])
        ->and($problems(['security' => [['username' => 'boss', 'password' => str_repeat('p', 73)]]]))
        ->toBe(['blog’s basic auth password in Dokploy is longer than ServerOS’s proxy takes (72 bytes). Use a shorter one in Dokploy and read it again.'])
        ->and($problems(['redirects' => [['regex' => '^https://www\\.(.*)', 'replacement' => 'https://$1', 'permanent' => true]]]))
        ->toBe(['blog has redirects in Dokploy, which ServerOS’s proxy wouldn’t carry over. Remove them in Dokploy and read the import again.']);
});

test('a domain that doesn’t answer from the machine, over HTTPS with a valid certificate, gives the ports back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffVerifying($workspace, $import);
    $verify = $import->fresh()->handoff_job_id;

    // The daemon gives each line its container's name.
    DaemonJob::query()->whereKey($verify)->update(['error' => json_encode(['message' => 'health check failed', 'output_tail' => [
        "serveros-dokploy-handoff-{$import->id}-handoff-1: unserved shop.example.com certificate",
        "serveros-dokploy-handoff-{$import->id}-handoff-1: unserved edge.example.com refused",
    ]])]);
    finishHandoffJob($verify, 'failed');

    $restore = collect(dokployHandoffJobsSent())->last();
    expect(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff'])->toMatchArray(['privileged' => true])
        ->and($import->fresh())->handoff_state->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe("These domains didn’t answer from ServerOS’s proxy, so Dokploy’s Traefik has the ports again:\nshop.example.com: no valid certificate over HTTPS\nedge.example.com: nothing answered")
        ->and(Activity::query()->where('action', 'import.handed')->exists())->toBeFalse();
});

test('the check asks for each domain as a visitor would, from the machine, and names each that doesn’t answer', function () {
    $dir = sys_get_temp_dir().'/verify-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    // Over HTTPS, one with a valid certificate, one asking for a login; one whose certificate isn't valid; and one over plain HTTP.
    file_put_contents("{$dir}/bin/wget", <<<'SH'
        #!/bin/sh
        for url; do :; done
        echo "$url" >> "$CALLS"
        case "$url" in
          https://good.example.com/) exit 0;;
          https://login.example.com/) echo 'wget: server returned error: HTTP/1.1 401 Unauthorized' >&2; exit 1;;
          https://bad.example.com/) echo '...:error:0A000086:SSL routines:tls_post_process_server_certificate:certificate verify failed:...' >&2; echo 'ssl_client: SSL_connect' >&2; exit 1;;
          http://plain.example.com/) exit 0;;
        esac
        echo 'wget: can'"'"'t connect to remote host (127.0.0.1): Connection refused' >&2
        exit 1
        SH);
    file_put_contents("{$dir}/bin/sleep", "#!/bin/sh\nexit 0\n");
    chmod("{$dir}/bin/wget", 0755);
    chmod("{$dir}/bin/sleep", 0755);
    touch("{$dir}/calls");
    $command = str_replace('/etc/hosts', "{$dir}/hosts", DokployHandoff::verifyCommand([['https', 'good.example.com'], ['https', 'login.example.com'], ['https', 'bad.example.com'], ['http', 'plain.example.com'], ['https', 'gone.example.com']], 0));
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' CALLS='.escapeshellarg("{$dir}/calls").' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);
    $hosts = (string) file_get_contents("{$dir}/hosts");
    $calls = array_values(array_filter(explode("\n", (string) file_get_contents("{$dir}/calls"))));
    exec('rm -rf '.escapeshellarg($dir));

    // Each name goes to the machine itself, and only the ones that didn't answer as they should are named.
    expect($hosts)->toBe("127.0.0.1 good.example.com\n127.0.0.1 login.example.com\n127.0.0.1 bad.example.com\n127.0.0.1 plain.example.com\n127.0.0.1 gone.example.com\n")
        ->and($calls)->toEqualCanonicalizing(['https://good.example.com/', 'https://login.example.com/', 'https://bad.example.com/', 'http://plain.example.com/', 'https://gone.example.com/'])
        ->and($code)->toBe(1)
        ->and($out)->toBe(['unserved bad.example.com certificate', 'unserved gone.example.com refused']);
});

test('a step says it’s done on the machine’s loopback only once its command succeeded', function () {
    $run = function (string $command) {
        $dir = sys_get_temp_dir().'/step-'.Str::random(8);
        mkdir("{$dir}/bin", 0777, true);
        // The clock: the end is worked out, then one turn of the loop, then it's past the end.
        file_put_contents("{$dir}/dates", "1000\n1000\n9999\n");
        file_put_contents("{$dir}/bin/date", "#!/bin/sh\nhead -n 1 \"\$DIR/dates\"\nsed -i 1d \"\$DIR/dates\"\n");
        file_put_contents("{$dir}/bin/nc", "#!/bin/sh\necho \"nc \$*\" >> \"\$DIR/calls\"\ncat > \"\$DIR/said\"\n");
        chmod("{$dir}/bin/date", 0755);
        chmod("{$dir}/bin/nc", 0755);
        exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' DIR='.escapeshellarg($dir).' sh -c '.escapeshellarg(DokployHandoff::step($command, 47123, 0)).' 2>&1', $out, $code);
        $calls = is_file("{$dir}/calls") ? trim((string) file_get_contents("{$dir}/calls")) : '';
        $said = is_file("{$dir}/said") ? (string) file_get_contents("{$dir}/said") : '';
        exec('rm -rf '.escapeshellarg($dir));

        return [$code, $out, $calls, $said];
    };

    // It failed: it exits as its command did, and never says it's done, so its deploy's health check fails.
    expect($run('echo "Dokploy’s Traefik restarts differently"; exit 3'))->toBe([3, ['Dokploy’s Traefik restarts differently'], '', '']);
    // It succeeded: it answers the health check on the machine's loopback.
    expect($run('echo stopped'))->toBe([0, ['stopped'], 'nc -l -s 127.0.0.1 -p 47123', "HTTP/1.0 200 OK\r\nContent-Length: 3\r\n\r\nok\n"]);
});

test('the page says how long the sites are down, and that Dokploy’s own page goes offline with Traefik', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // Each moved app's last deploy took a minute.
    DaemonJob::query()->update(['created_at' => now()->subMinute(), 'finished_at' => now()]);
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}");

    // One at a time, the one behind basic auth deployed twice: 1 + 1 + 2 minutes, one more for the first to install the proxy,
    // and the stop and the check.
    $page()->assertInertia(fn ($page) => $page->where('handoffMinutes', 6)
        ->where('handoffWarnings', ['Dokploy’s own page at dokploy.example.com goes offline with its Traefik. Reach it at http://203.0.113.10:3000 while ServerOS’s proxy has the ports.', 'ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (1 under example.com). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.', 'If a step stalls, the panel hands the ports back by itself. That needs the panel running: while it’s down, nothing does, and Dokploy’s Traefik stays stopped until it’s back.']));
    // Installed already, none has to install it.
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'], ['key' => 'systemd:caddy.service', 'name' => 'caddy']]]])->save();
    $page()->assertInertia(fn ($page) => $page->where('handoffMinutes', 5));
    // Read from an export, Dokploy's own page's domain isn't known: it's on the machine's port 3000 all the same.
    $import->forceFill(['source' => 'file', 'label' => 'shop.json.enc'])->save();
    $page()->assertInertia(fn ($page) => $page->where('handoffWarnings', ['While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://203.0.113.10:3000.', 'ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (1 under example.com). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.', 'If a step stalls, the panel hands the ports back by itself. That needs the panel running: while it’s down, nothing does, and Dokploy’s Traefik stays stopped until it’s back.']));
});

test('a handoff that stalls once Traefik may have stopped is handed back by itself', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $storefront = ImportItem::query()->where('service', 'storefront')->sole();

    // On its way: left alone.
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('routing');

    // The deploy's word never came, and its time is up.
    DaemonJob::query()->whereKey($storefront->handoff_job_id)->update(['state' => 'running', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    Import::query()->whereKey($import->id)->update(['updated_at' => now()->subMinutes(10)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();

    $restore = collect(dokployHandoffJobsSent())->last();
    expect($import->fresh())->handoff_state->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe('It stalled partway, so Dokploy’s Traefik got the ports back by itself.')
        ->and(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff'])->toMatchArray(['privileged' => true, 'image' => 'docker:27-cli@sha256:851f91d241214e7c6db86513b270d58776379aacc5eb9c4a87e5b47115e3065c'])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.handoff_stalled')->sole()))
        ->toContain('handed ports 80 and 443 back to Dokploy by itself, after the handoff stalled, for the import from https://dokploy.example.com');

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restored');
});

test('a handoff with Traefik stopped longer than it may take is handed back, though its deploys still say they’re running', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    Import::query()->whereKey($import->id)->update(['handed_at' => now()->subMinutes(31)]);

    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

test('a machine that goes offline with Traefik stopped gets the ports back as soon as it’s back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $machine->forceFill(['certificate_serial' => 'a1b2c3d4e5f6', 'last_seen_at' => now()->subMinutes(5)])->save();
    $sent = count(dokployHandoffJobsSent());

    // Nothing can reach it: the restore waits for it.
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh())->handoff_state->toBe('awaiting')
        ->and($import->fresh()->handoff_note)->toBe('old-box went offline while the ports were handed over. Dokploy’s Traefik gets them back as soon as it’s back.')
        ->and(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse()
        ->and(count(dokployHandoffJobsSent()))->toBe($sent);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(count(dokployHandoffJobsSent()))->toBe($sent);

    // The daemon says hello again: the restore goes out at once.
    $this->postJson('/api/gateway/hello', [
        'serial' => 'a1b2c3d4e5f6',
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.1.1-pre.53', 'supported_majors' => [1], 'facts' => ['docker_version' => '28.5.0']],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $restore = collect(dokployHandoffJobsSent())->last();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($restore['service'])->toBe("dokploy-handoff-{$import->id}")
        ->and(composeInterpolated(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik');
});

test('a restore that can’t reach the machine waits for it, and the watchdog sends it once it’s back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $machine->forceFill(['last_seen_at' => now()->subMinutes(2)])->save();

    // The first app didn't take its domains while the machine dropped.
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_state)->toBe('awaiting')
        ->and($import->fresh()->handoff_note)->toContain('old-box is offline. Dokploy’s Traefik gets the ports back as soon as it’s back.');

    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(collect(dokployHandoffJobsSent())->last()['service'])->toBe("dokploy-handoff-{$import->id}");
});

test('the watchdog runs every minute', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'imports:watch-handoffs'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

test('handing back is refused while other apps on the machine have domains on ServerOS’s proxy', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now(), 'handoff_facts' => ['restart' => 'always', 'dashboard' => []]])->save();
    // The moved apps, a handoff step, and an app given a domain since.
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'],
        ['key' => 'docker:s1', 'name' => 'serveros-storefront-aaaaaaa', 'status' => 'running'],
        ['key' => 'docker:b1', 'name' => 'serveros-blog-1', 'status' => 'running', 'details' => ['compose_project' => 'serveros-blog']],
    ]]])->save();
    DaemonJob::query()->where('service', 'storefront')->sole()->forceFill(['command' => ['job' => ['type' => 'deploy', 'service' => 'storefront', 'image' => 'nginx', 'port' => 3000, 'domains' => ['shop.example.com'], 'commit' => str_repeat('a', 40)]]])->save();
    $blog = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'blog',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'blog', 'repo' => '', 'files' => ['compose.yaml' => 'services: {}'], 'compose_file' => 'compose.yaml', 'domains' => ['Blog.Example.com'], 'port' => 8080]]]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: blog.example.com. Handing back would take them offline, since only one of the two can have ports 80 and 443. Take those domains off their apps first, then hand back.']);
    expect($import->fresh()->handoff_state)->toBe('handed')
        ->and(dokployHandoffJobsSent())->toBe([]);

    // Taken off: it hands back.
    $blog->forceFill(['command' => ['job' => [...$blog->command['job'], 'domains' => []]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

/** Another app on the machine, not the import's, given a domain on ServerOS's proxy. */
function handoffOtherApp(Machine $machine): DaemonJob
{
    $machine->refresh()->forceFill(['inventory' => ['services' => [...$machine->inventory['services'],
        ['key' => 'docker:b1', 'name' => 'serveros-blog-1', 'status' => 'running', 'details' => ['compose_project' => 'serveros-blog']]]]])->save();

    return DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $machine->workspace->owner_id, 'kind' => 'deploy', 'service' => 'blog',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'blog', 'image' => 'ghost', 'domains' => ['blog.example.com'], 'port' => 2368]]]);
}

/** How many hand backs (starting Traefik again) were sent to the machine. */
function handoffRestoresSent(): int
{
    return collect(dokployHandoffJobsSent())->filter(fn (array $job) => is_string($job['files']['compose.yaml'] ?? null)
        && str_contains(composeInterpolated((string) (Yaml::parse($job['files']['compose.yaml'])['services']['handoff']['command'][2] ?? '')), 'docker start dokploy-traefik'))->count();
}

/*
 * Each way a handoff goes back by itself. Each drives the import to just before it, gives another app a domain on ServerOS's
 * proxy when $other says so, then sets it off, and says what went wrong in words that hold either way, or null.
 */
dataset('handoff goes back by itself', [
    'the stop failed' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
        $other && handoffOtherApp($machine);
        DaemonJob::query()->whereKey($import->fresh()->handoff_job_id)->update(['error' => json_encode(['message' => 'health check failed'])]);
        finishHandoffJob($import->fresh()->handoff_job_id, 'failed');

        return 'Couldn’t stop Dokploy’s Traefik: health check failed';
    }],
    'something changed before the apps went' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
        $other && handoffOtherApp($machine);
        $machine->refresh()->forceFill(['proxy' => 'none'])->save();
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');

        return 'old-box is set to use no reverse proxy. Choose one for it first, and that one takes the ports.';
    }],
    'something changed while the apps went' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        handoffStopped($workspace, $import);
        finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
        finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
        foreach (range(1, 2) as $step) {
            finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
        }
        $other && handoffOtherApp($machine);
        $machine->refresh()->forceFill(['proxy' => 'none'])->save();
        finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');

        return 'old-box is set to use no reverse proxy. Choose one for it first, and that one takes the ports.';
    }],
    'an app didn’t take its domains' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        handoffStopped($workspace, $import);
        $other && handoffOtherApp($machine);
        DaemonJob::query()->whereKey(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id)->update(['error' => json_encode(['message' => 'image not found'])]);
        finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');

        return "These apps didn’t take their domains:\nadmin: Not tried: an app before it didn’t take its domains.\nstorefront: image not found\nedge: Not tried: an app before it didn’t take its domains.";
    }],
    'the check couldn’t be sent' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        handoffStopped($workspace, $import);
        finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
        finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
        foreach (range(1, 2) as $step) {
            finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
        }
        $other && handoffOtherApp($machine);
        // The gateway refuses the check, and only the check.
        Http::swap(new Factory);
        Http::fake(['127.0.0.1:8090/*' => fn (GatewayRequest $request) => str_contains((string) (json_decode($request->body(), true)['command']['job']['files']['compose.yaml'] ?? ''), 'unserved')
            ? Http::response([], 404) : Http::response(['queued' => true], 202)]);
        finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');

        return 'The daemon disconnected before the job could be queued.';
    }],
    'a domain didn’t answer' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        handoffVerifying($workspace, $import);
        $other && handoffOtherApp($machine);
        DaemonJob::query()->whereKey($import->fresh()->handoff_job_id)->update(['error' => json_encode(['message' => 'health check failed', 'output_tail' => [
            "serveros-dokploy-handoff-{$import->id}-handoff-1: unserved shop.example.com certificate",
        ]])]);
        finishHandoffJob($import->fresh()->handoff_job_id, 'failed');

        return "These domains didn’t answer from ServerOS’s proxy:\nshop.example.com: no valid certificate over HTTPS";
    }],
    'a step stalled' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        handoffStopped($workspace, $import);
        $other && handoffOtherApp($machine);
        DaemonJob::query()->whereKey(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id)
            ->update(['state' => 'running', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
        Import::query()->whereKey($import->id)->update(['updated_at' => now()->subMinutes(10)]);
        test()->artisan('imports:watch-handoffs')->assertSuccessful();
        // It's said to have gone back only when it did.
        expect(Activity::query()->where('action', 'import.handoff_stalled')->exists())->toBe(! $other);

        return 'It stalled partway.';
    }],
    'a hand back that didn’t finish is tried again' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handed_at' => now()->subHour(),
            'handoff_note' => 'Couldn’t give the ports back to Dokploy’s Traefik: gave up after 150s',
            'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => [], 'restores' => 1]), 'updated_at' => now()->subHour()]);
        $other && handoffOtherApp($machine);
        test()->artisan('imports:watch-handoffs')->assertSuccessful();

        return 'Couldn’t give the ports back to Dokploy’s Traefik: gave up after 150s';
    }],
    'the machine is back' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        Import::query()->whereKey($import->id)->update(['handoff_state' => 'awaiting', 'handoff_job_id' => null, 'handed_at' => now()->subHour(),
            'handoff_note' => 'old-box went offline while the ports were handed over. Dokploy’s Traefik gets them back as soon as it’s back.',
            'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => []])]);
        $other && handoffOtherApp($machine);
        app(DokployHandoff::class)->machineBack($machine->fresh());

        return null;
    }],
    'a stop went out after the handoff was taken over' => [function (Workspace $workspace, Machine $machine, Import $import, bool $other): ?string {
        test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
        // While the stop is on its way, a hand back takes the handoff over and finishes, and another app gets a domain.
        Http::swap(new Factory);
        Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use ($import, $machine, $other) {
            if (str_contains((string) (json_decode($request->body(), true)['command']['job']['files']['compose.yaml'] ?? ''), 'sha256sum')) {
                Import::query()->whereKey($import->id)->update(['handoff_state' => 'restored', 'handed_at' => null, 'updated_at' => now()->addMinute()]);
                $other && handoffOtherApp($machine);
            }

            return Http::response(['queued' => true], 202);
        }]);
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

        return null;
    }],
]);

test('a handoff that goes back by itself leaves the ports with ServerOS’s proxy while other apps have domains on it, and says so', function (Closure $path) {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $cause = $path($workspace, $machine, $import, true);
    $kept = 'Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: blog.example.com. It wasn’t given the ports back, to keep them online. Take those domains off their apps, or give them to Dokploy, then hand back.';

    // Traefik isn't started, so ServerOS's proxy keeps the ports and the other app's domain stays online.
    expect(handoffRestoresSent())->toBe(0)
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe(trim(($cause ?? '')."\n".$kept))
        ->and($import->fresh()->handoff_facts['settled'] ?? null)->toBeTrue()
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.handoff_failed')->sole()))
        ->toContain('couldn’t hand ports 80 and 443 over for the import from https://dokploy.example.com')
        // Hand back stays open, for once those domains are dealt with.
        ->and(app(DokployHandoff::class)->givesBack($import->fresh()))->toBeTrue();

    // The watchdog doesn't try it again by itself, however long it waits.
    Import::query()->whereKey($import->id)->update(['updated_at' => now()->subHours(2)]);
    $machine->refresh()->forceFill(['last_seen_at' => now()])->save();
    test()->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(handoffRestoresSent())->toBe(0)
        ->and($import->fresh()->handoff_state)->toBe('failed');

    // Nor once they're taken off their apps: a person hands back, and then it goes.
    DaemonJob::query()->where('service', 'blog')->delete();
    test()->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(handoffRestoresSent())->toBe(0);
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(handoffRestoresSent())->toBe(1)
        ->and($import->fresh()->handoff_state)->toBe('restoring');
})->with('handoff goes back by itself');

test('a handoff that goes back by itself gives Traefik the ports again when no other app has a domain on ServerOS’s proxy', function (Closure $path) {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $path($workspace, $machine, $import, false);

    expect(handoffRestoresSent())->toBe(1)
        ->and($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_note ?? '')->not->toContain('has no route for');
})->with('handoff goes back by itself');

test('a handoff doesn’t start, or stop Traefik, while other apps have domains on ServerOS’s proxy', function () {
    $refused = 'Apps on old-box have domains on ServerOS’s proxy that Dokploy’s Traefik has no route for: blog.example.com. If the handoff failed, it couldn’t give the ports back by itself. Take those domains off their apps, or give them to Dokploy, then hand the ports over.';

    // Before it starts: nothing is asked.
    [$workspace, $machine, $import] = dokployHandoffImport();
    $blog = handoffOtherApp($machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasErrors(['import' => $refused]);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);
    // Taken off: it starts.
    $blog->forceFill(['command' => ['job' => [...$blog->command['job'], 'domains' => []]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');

    // Given while Traefik was asked: Traefik isn't stopped.
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    handoffOtherApp($machine);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()->handoff_note->toBe($refused)
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);
});

test('Traefik restarts as it did before the handoff once it has the ports back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true', 'restart_policy' => 'unless-stopped']]]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    // The stop goes ahead only while it still restarts that way.
    $stop = collect(dokployHandoffJobsSent())->last();
    expect(composeInterpolated(Yaml::parse($stop['files']['compose.yaml'])['services']['handoff']['command'][2]))
        ->toContain('[ "$(docker inspect -f \'{{.HostConfig.RestartPolicy.Name}}\' dokploy-traefik)" = "unless-stopped" ]');

    // It said so, and stopped: the restore puts back how it restarts.
    DaemonJob::query()->whereKey($import->fresh()->handoff_job_id)->update(['error' => json_encode(['message' => 'health check failed', 'output_tail' => [
        "serveros-dokploy-handoff-{$import->id}-handoff-1: Dokploy’s Traefik restarts differently than when it was checked, so it wasn’t stopped. Hand over the ports again to check it again.",
    ]])]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    $restore = collect(dokployHandoffJobsSent())->last();
    expect(composeInterpolated(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker update --restart=unless-stopped dokploy-traefik && docker start dokploy-traefik')
        // In the script's own words, without the container's name the daemon puts before each line.
        ->and($import->fresh()->handoff_note)->toBe('Couldn’t stop Dokploy’s Traefik: Dokploy’s Traefik restarts differently than when it was checked, so it wasn’t stopped. Hand over the ports again to check it again.');

    // Not known yet: nothing starts.
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true']]]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'old-box hasn’t said yet how Dokploy’s Traefik restarts, which a hand back puts back. Wait a minute for it to report its services, then try again.']);
});

test('no handoff while a database still copies, and an import handed over keeps what it read and isn’t read again mid-step', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $copying = ImportItem::query()->whereNotNull('service')->first();
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:pg1', 'state' => 'running', 'command' => ['job' => ['type' => 'service_exec']]]);
    $copying->forceFill(['data_state' => 'copying', 'data_job_id' => $job->id])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'A database’s data is still copying. Wait for it to finish, then hand the ports over.']);
    expect($import->fresh()->handoff_state)->toBeNull();

    // Handed over a month ago: hand back reads it, so it stays.
    $copying->forceFill(['data_state' => 'copied', 'data_job_id' => null])->save();
    $import->forceFill(['label' => 'https://dokploy.example.com', 'source' => 'api', 'read_at' => now()->subDays(40), 'handoff_state' => 'handed', 'handed_at' => now()->subDays(35)])->save();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($import->fresh()->snapshot)->not->toBeNull();

    $import->forceFill(['handoff_state' => 'routing'])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => 'It’s handing the ports over. Wait for it to finish, then read it again.']);
});

test('every step reaches the machine’s shell as written, through the Compose file it’s deployed with', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    // The stop, the first step that goes out as a Compose file.
    $step = collect(dokployHandoffJobsSent())->last();
    $command = Yaml::parse($step['files']['compose.yaml'])['services']['handoff']['command'][2];
    $shell = composeInterpolated($command);
    // Its own variables survive: Compose would have emptied an unescaped $end, and BusyBox then stops with "out of range".
    expect($shell)->toContain('end=$(( $(date +%s) + ')->toContain('[ "$(date +%s)" -lt "$end" ]')->toContain(') || exit $?')
        ->and(str_replace('$$', '', $command))->not->toContain('$');
    exec('sh -n -c '.escapeshellarg($shell).' 2>&1', $out, $code);
    expect($code)->toBe(0);
});

test('a step runs only once: brought up again, as the daemon does with the release before a deploy that failed, it does nothing', function () {
    $dir = sys_get_temp_dir().'/once-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    mkdir("{$dir}/marks");
    file_put_contents("{$dir}/bin/nc", "#!/bin/sh\necho \"nc \$*\" >> \"\$DIR/calls\"\n");
    file_put_contents("{$dir}/bin/date", "#!/bin/sh\nhead -n 1 \"\$DIR/dates\"\nsed -i 1d \"\$DIR/dates\"\n");
    chmod("{$dir}/bin/nc", 0755);
    chmod("{$dir}/bin/date", 0755);
    // The machine's marks, kept here instead.
    $run = function (string $script) use ($dir) {
        // The clock: the end is worked out, then one turn of the loop, then it's past the end.
        file_put_contents("{$dir}/dates", "1000\n1000\n9999\n");
        $out = [];
        exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' DIR='.escapeshellarg($dir).' sh -c '.escapeshellarg(str_replace('/marks/', "{$dir}/marks/", $script)).' 2>&1', $out, $code);

        return [$code, $out, is_file("{$dir}/ran") ? count((array) file("{$dir}/ran")) : 0];
    };
    $stop = DokployHandoff::step('echo stopped >> "$DIR/ran"', 47100, 0, 'stop-'.str_repeat('a', 32), required: true);

    // The first time it runs, and leaves its mark.
    expect($run($stop))->toBe([0, [], 1])
        ->and(is_dir("{$dir}/marks/stop-".str_repeat('a', 32)))->toBeTrue();
    // Again (the daemon putting this release back after a later step's deploy failed, or someone starting its container): it
    // finds its mark, and stops before its command, without saying it's done.
    $calls = (string) file_get_contents("{$dir}/calls");
    expect($run($stop))->toBe([0, ['This step ran before, so it didn’t run again.'], 1])
        ->and((string) file_get_contents("{$dir}/calls"))->toBe($calls);

    // The stop doesn't run at all when it can't leave its mark; the other steps run all the same.
    exec('rm -rf '.escapeshellarg("{$dir}/marks"));
    [$code, $out, $ran] = $run(DokployHandoff::step('echo stopped >> "$DIR/ran"', 47100, 0, 'stop-'.str_repeat('b', 32), required: true));
    expect([$code, end($out), $ran])->toBe([1, 'This step couldn’t note on the machine that it ran, so it didn’t run.', 1])
        ->and($run(DokployHandoff::step('echo restored >> "$DIR/ran"', 47100, 0, 'restore-'.str_repeat('c', 32)))[2])->toBe(2);
    exec('rm -rf '.escapeshellarg($dir));

    // Each run of a step has a mark of its own: a hand back sent twice runs twice.
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $marks = collect(dokployHandoffJobsSent())->map(fn (array $job) => stepMark(Yaml::parse($job['files']['compose.yaml'])['services']['handoff']));
    expect($marks)->toHaveCount(2)
        ->and($marks[0])->toStartWith('restore-')
        ->and($marks[0])->not->toBe($marks[1]);
});

test('a hand back that didn’t finish is tried again by itself, less often each time', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    // Time passes, with the machine reporting in.
    $later = function (int $seconds) use ($machine) {
        test()->travel($seconds)->seconds();
        $machine->forceFill(['last_seen_at' => now()])->save();
    };
    // The first app doesn't take its domains, and the hand back never reaches the machine.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response([], 404)]);
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    // Not at once.
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('failed')
        ->and(dokployHandoffJobsSent())->toBe([]);

    // A minute later, it's sent again.
    $later(61);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    $restore = collect(dokployHandoffJobsSent())->sole();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe('The hand back didn’t finish, so ServerOS is trying again by itself (1 of 6).')
        ->and(composeInterpolated(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.handoff_retry')->sole()))
        ->toContain('tried again by itself to hand ports 80 and 443 back to Dokploy, after the last try didn’t finish, for the import from https://dokploy.example.com');

    // That one runs out of time on the machine: the next waits two minutes.
    finishHandoffJob($import->fresh()->handoff_job_id, 'timed_out');
    expect($import->fresh()->handoff_state)->toBe('failed');
    $later(61);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('failed');
    $later(60);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh())->handoff_state->toBe('restoring')
        ->handoff_note->toBe('The hand back didn’t finish, so ServerOS is trying again by itself (2 of 6).');

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull();
});

test('a hand back isn’t tried again by itself when something serves the ports, after six tries, or for apps it would take offline', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $failed = function (array $facts) use ($import) {
        Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handed_at' => now()->subHour(),
            'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => [], ...$facts]), 'updated_at' => now()->subHour()]);
    };

    // The last try said something serves the ports all the same (the proxy took them again): trying again would only take
    // them off it for a while.
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true]);
    DaemonJob::query()->whereKey($import->fresh()->handoff_job_id)->update(['error' => json_encode(['message' => 'health check failed', 'output_tail' => [
        "serveros-dokploy-handoff-{$import->id}-handoff-1: Dokploy’s Traefik didn’t start, or didn’t get the ports, so ServerOS’s proxy has them again.",
        "serveros-dokploy-handoff-{$import->id}-handoff-1: serveros-handoff: settled",
    ]])]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_facts['settled'] ?? null)->toBeTrue()
        ->and($import->fresh()->handoff_note)->toBe("Couldn’t give the ports back to Dokploy’s Traefik: Dokploy’s Traefik didn’t start, or didn’t get the ports, so ServerOS’s proxy has them again.\nSomething still serves the ports, so ServerOS doesn’t try again by itself. Hand back to try again.");
    $sent = count(dokployHandoffJobsSent());
    Import::query()->whereKey($import->id)->update(['updated_at' => now()->subHour()]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(count(dokployHandoffJobsSent()))->toBe($sent);

    // Six tries, the last of which says it has stopped.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'restoring', 'handoff_note' => null, 'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => [], 'restores' => 6])]);
    DaemonJob::query()->whereKey($import->fresh()->handoff_job_id)->update(['error' => json_encode(['message' => 'gave up after 150s'])]);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_note)->toEndWith('ServerOS tried 6 times by itself, and has stopped. Hand back to try again.');
    $failed(['restores' => 6]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(count(dokployHandoffJobsSent()))->toBe($sent);

    // Another app has a domain on ServerOS's proxy now, which handing back would take offline.
    $failed(['restores' => 1]);
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'],
        ['key' => 'docker:b1', 'name' => 'serveros-blog-1', 'status' => 'running', 'details' => ['compose_project' => 'serveros-blog']]]]])->save();
    $blog = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'blog',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'blog', 'domains' => ['blog.example.com'], 'port' => 8080]]]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and($import->fresh()->handoff_state)->toBe('failed');
    $blog->delete();

    // A check that failed before Traefik was touched has nothing to give back.
    $failed(['restores' => 0]);
    Import::query()->whereKey($import->id)->update(['handed_at' => null]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(count(dokployHandoffJobsSent()))->toBe($sent);

    // A person handing back starts the tries over.
    $failed(['restores' => 6, 'settled' => true]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_facts)->toBe(['restart' => 'always', 'dashboard' => []]);
});

test('Hand back takes over a step on its way, as it does a stuck one, and the restore goes after it on the machine', function () {
    $back = fn (Workspace $workspace, Import $import) => test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true]);

    // Asking Traefik: only the check stops, since nothing changed, and its answer, coming late, sends nothing.
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    $check = $import->fresh()->handoff_job_id;
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse();
    $back($workspace, $import)->assertSessionHasNoErrors();
    finishHandoffJob($check, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);

    // Stopping Traefik: the restore is the same service as the stop, so the daemon runs it once the stop is done. The stop's
    // word, coming after, changes nothing.
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    $stop = $import->fresh()->handoff_job_id;
    $back($workspace, $import)->assertSessionHasNoErrors();
    [$stopSpec, $restoreSpec] = collect(dokployHandoffJobsSent())->where('type', 'deploy')->values()->slice(-2)->values()->all();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($restoreSpec['service'])->toBe($stopSpec['service'])
        ->and(stepMark(Yaml::parse($restoreSpec['files']['compose.yaml'])['services']['handoff']))->toStartWith('restore-');
    finishHandoffJob($stop, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restoring');
});

test('Hand back takes over while the apps get their domains, or each domain is asked for, but not while it hands back already', function (string $step) {
    [$workspace, , $import] = dokployHandoffImport();
    $step === 'routing' ? handoffStopped($workspace, $import) : handoffVerifying($workspace, $import);
    expect(Imports::present($import->fresh())['handoff'])->toMatchArray(['state' => $step, 'stale' => false]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring');
    // An app still deploying, done after, isn't taken further.
    $sent = count(dokployHandoffJobsSent());
    if ($step === 'routing') {
        finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    }
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(count(dokployHandoffJobsSent()))->toBe($sent);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'It’s handing the ports back already. Wait for it to finish.']);
})->with(['routing', 'verifying']);

test('a job lost in a quick reboot is noticed soon after the machine is back, not once its time is up', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $storefront = DaemonJob::query()->findOrFail(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id);

    // The machine restarts and says hello again; the deploy sent before never reached it, so nothing is said of it.
    $this->travel(30)->seconds();
    $machine->forceFill(['connected_at' => now(), 'last_seen_at' => now()])->save();
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse();

    // Three minutes on, with no word of it since: it's lost, and the handoff is handed back.
    $this->travel(190)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    // One that spoke since the machine came back is still running.
    DaemonJob::query()->whereKey($storefront->id)->update(['updated_at' => now()->subMinute()]);
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeFalse();
    DaemonJob::query()->whereKey($storefront->id)->update(['updated_at' => now()->subMinutes(4)]);
    expect(Imports::present($import->fresh())['handoff']['stale'])->toBeTrue();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh())->handoff_state->toBe('restoring')
        ->handoff_note->toBe('It stalled partway, so Dokploy’s Traefik got the ports back by itself.');
});

test('each step’s container is removed once its step is done, and nothing else', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now(), 'handoff_facts' => ['restart' => 'always', 'dashboard' => []]])->save();
    $service = "dokploy-handoff-{$import->id}";
    // Its steps went out, as the handoff sends them.
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => $service, 'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    $step = fn (string $key) => ['key' => $key, 'name' => "serveros-{$service}-handoff-1", 'status' => 'exited', 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$service}"]];
    $report = fn (array $also) => test()->postJson("/api/gateway/machines/{$machine->uid}/ingest", ['envelopes' => [['v' => 1, 'kind' => 'inventory', 'payload' => [
        'scanned_at' => now()->timestamp, 'complete' => true, 'listeners' => [], 'unknown' => [], 'warnings' => [],
        'services' => [
            ['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['managed' => 'true', 'restart_policy' => 'always']],
            ['key' => 'docker:b1', 'name' => 'serveros-blog-web-1', 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-blog']],
            ...$also,
        ],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $removals = fn () => collect(dokployHandoffJobsSent())->where('type', 'service_remove')->values()->all();

    // The machine reports the last step's container: only it is removed, keeping what it holds (nothing), and only once.
    $report([$step('docker:h1')]);
    $report([$step('docker:h1')]);
    expect($removals())->toBe([['type' => 'service_remove', 'service' => 'docker:h1', 'delete_data' => false, 'delete_adopted_volumes' => false]]);

    // While it's being removed, no step goes out beside it: the removal takes every container of the step's service.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'ServerOS is removing the last step’s container on old-box. Try again in a minute.']);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();
    // Nor does the watchdog try the hand back again by itself until the removal is done, and the wait costs it no try.
    $this->travel(61)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('failed')
        ->and($import->fresh()->handoff_facts['restores'] ?? 0)->toBe(0)
        ->and(Activity::query()->where('action', 'import.handoff_retry')->exists())->toBeFalse()
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);

    // Partway through a handoff, or while a step runs, the next step may go out at any moment: left for later.
    DaemonJob::query()->where('kind', 'service_remove')->update(['state' => 'failed', 'finished_at' => now()]);
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'routing']);
    $report([$step('docker:h2')]);
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'handed']);
    $running = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => $service, 'state' => 'running', 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    $report([$step('docker:h2')]);
    expect($removals())->toHaveCount(1);

    // Once it's done, it goes; and one whose removal failed is tried again a while later, by the watchdog.
    $running->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $report([$step('docker:h1'), $step('docker:h2')]);
    expect(collect($removals())->pluck('service')->all())->toBe(['docker:h1', 'docker:h2']);
    $this->travel(11)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(collect($removals())->pluck('service')->all())->toBe(['docker:h1', 'docker:h2', 'docker:h1', 'docker:h2']);

    // A step that failed is looked for on the machine, since no fresh look follows a failed deploy.
    $machine->forceFill(['rescan_wanted_at' => null])->save();
    $running->forceFill(['state' => 'running', 'finished_at' => null])->save();
    finishHandoffJob($running->id, 'failed');
    expect($machine->fresh()->rescan_wanted_at)->not->toBeNull();
});

test('before handing over, the page says where Dokploy’s dashboard is, read at the machine’s port 3000 too, and that only the panel hands back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['label' => 'http://203.0.113.10:3000'])->save();

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(fn ($page) => $page->where('handoffWarnings', [
        'While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://203.0.113.10:3000.',
        'ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (1 under example.com). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.',
        'If a step stalls, the panel hands the ports back by itself. That needs the panel running: while it’s down, nothing does, and Dokploy’s Traefik stays stopped until it’s back.',
    ]));

    // Handed over with no domain of Dokploy's own in Traefik: the note says where its dashboard is all the same.
    $routers = collect(json_decode(dokployRouters(), true))->reject(fn (array $router) => $router['name'] === 'dokploy-router-app@file')->values()->all();
    handoffStopped($workspace, $import, traefikAnswer((string) json_encode($routers)));
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    foreach (range(1, 3) as $step) {
        finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
    }
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('handed')
        ->and($import->fresh()->handoff_note)->toEndWith("\nWhile ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://203.0.113.10:3000.");
});

test('each way a handoff ends failed once Traefik may have stopped is handed back by the watchdog', function (string $path) {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $gateway = function (int $status) {
        Http::swap(new Factory);
        Http::fake(['127.0.0.1:8090/*' => Http::response($status === 202 ? ['queued' => true] : [], $status)]);
    };
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    if ($path === 'stop not sent') {
        // The gateway answers with an error: the stop may have reached the machine all the same.
        $gateway(404);
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    } elseif ($path === 'machine gone after the stop') {
        // The stop worked, and the machine dropped before the apps went out.
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
        $machine->forceFill(['disconnected_at' => now()])->save();
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
        $machine->forceFill(['disconnected_at' => null])->save();
    } else {
        // An app didn't take its domains, and the restore couldn't be sent, with the machine online.
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
        finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
        $gateway(404);
        finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    }
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull();
    $gateway(202);
    $sent = count(dokployHandoffJobsSent());

    // A minute on, with the machine reporting in: the restore goes out by itself.
    $this->travel(61)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    $restore = collect(dokployHandoffJobsSent())->last();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(count(dokployHandoffJobsSent()))->toBe($sent + 1)
        ->and($restore['service'])->toBe("dokploy-handoff-{$import->id}")
        ->and(composeInterpolated(Yaml::parse($restore['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik');
})->with(['stop not sent', 'machine gone after the stop', 'restore not sent']);

test('handing over is off unless the panel turns it on: no button, no plan, no route, and no tool for agents', function () {
    // As a panel has it, with nothing set.
    expect(config('imports.dokploy.handoff'))->toBeFalse();
    [$workspace, , $import] = dokployHandoffImport();
    config()->set('imports.dokploy.handoff', false);

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(fn ($page) => $page
        ->where('handoffEnabled', false)->where('handable', 0)->where('handoffProblems', [])->where('handoffWarnings', []));
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertNotFound();
    // Nothing to give back either.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertNotFound();

    $key = mcpKey($workspace);
    expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name'))->not->toContain('hand_over_import_ports')
        ->and(mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id])['error'])->toBeTrue();
    [, $secret] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', "Bearer {$secret}")->postJson("/api/v1/imports/{$import->id}/handoff")
        ->assertNotFound();
    expect(fn () => app(DokployHandoff::class)->start($import->fresh(), $workspace->owner))->toThrow(RuntimeException::class, 'Handing the ports over is turned off on this panel.')
        ->and($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);
});

test('turned off partway, nothing more stops Traefik, and what may have stopped it is still handed back', function () {
    // Asking Traefik when it's turned off: its answer stops nothing.
    [$workspace, , $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    config()->set('imports.dokploy.handoff', false);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe('Nothing changed: handing the ports over was turned off on this panel.')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['service_exec']);

    // Traefik stopped, then it's turned off and the handoff stalls: the watchdog hands it back all the same.
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    config()->set('imports.dokploy.handoff', false);
    Import::query()->whereKey($import->id)->update(['handed_at' => now()->subMinutes(31)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('restoring');

    // And a person can hand back what's on ServerOS's proxy, though handing over isn't there.
    DaemonJob::query()->where('service', "dokploy-handoff-{$import->id}")->update(['state' => 'succeeded', 'finished_at' => now()]);
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'handed', 'handoff_job_id' => null]);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(fn ($page) => $page
        ->where('handoffEnabled', false)->where('summary.handoff.state', 'handed')->where('handable', 0));
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertNotFound();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring');

    // Once handed back, the watchdog has nothing of it to look after: a step's container left on the machine is for the
    // machine's next report to remove, not the watchdog.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull();
    $machine->forceFill(['last_seen_at' => now(), 'inventory' => ['services' => [...$machine->inventory['services'],
        ['key' => 'docker:h9', 'name' => "serveros-dokploy-handoff-{$import->id}-handoff-1", 'status' => 'exited', 'details' => ['managed' => 'true', 'compose_project' => "serveros-dokploy-handoff-{$import->id}"]]]]])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(collect(dokployHandoffJobsSent())->where('type', 'service_remove')->all())->toBe([]);
    config()->set('imports.dokploy.handoff', true);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(collect(dokployHandoffJobsSent())->where('type', 'service_remove')->pluck('service')->values()->all())->toBe(['docker:h9']);
});

/**
 * One more moved app with these HTTPS domains, its item and its deploy.
 *
 * @param  list<string>  $hosts
 */
function handoffAppWith(Import $import, Machine $machine, array $hosts): void
{
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'][] = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'env', 'name' => 'production']],
        'services' => [['kind' => 'application', 'applicationId' => 'many', 'environmentId' => 'env', 'name' => 'many', 'appName' => 'shop-many-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
            'domains' => array_map(fn (string $host) => ['host' => $host, 'path' => '/', 'port' => 80, 'https' => true], $hosts)]],
    ]])['projects'][0]['environments'][0]['services'][0];
    $import->forceFill(['snapshot' => $snapshot])->save();
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $import->user_id, 'kind' => 'deploy', 'service' => 'many',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'many', 'image' => 'nginx', 'port' => 80, 'domains' => [], 'commit' => str_repeat('e', 40)]]]);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'application:many', 'service' => 'many', 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);
}

test('more HTTPS domains under one registered domain than Let’s Encrypt can give certificates for stop the handoff before anything changes', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // shop.example.com, and 20 more under example.com; two under example.co.uk, a registered domain of its own.
    handoffAppWith($import, $machine, [...array_map(fn (int $n) => "s{$n}.example.com", range(1, 20)), 'a.example.co.uk', 'b.example.co.uk']);
    $plan = fn () => app(DokployHandoff::class)->plan($import->fresh(), $machine->fresh());
    $refused = '21 HTTPS domains here are under example.com, more than ServerOS hands over at once (20). Its proxy gets a new Let’s Encrypt certificate for each, and Let’s Encrypt gives at most 50 a week for one registered domain: past that, certificates fail partway and the ports go back to Dokploy. Take some off in Dokploy and read the import again.';

    expect(DokployHandoff::registered('shop.example.com'))->toBe('example.com')
        ->and(DokployHandoff::registered('a.b.example.co.uk'))->toBe('example.co.uk')
        ->and(DokployHandoff::registered('Example.COM.'))->toBe('example.com')
        ->and(DokployHandoff::registered('app.203-0-113-10.sslip.io'))->toBe('203-0-113-10.sslip.io')
        ->and($plan()['problems'])->toBe([$refused]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasErrors(['import' => $refused]);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // A panel can allow more; that a handoff tried again asks again for what it didn't get is said before.
    config()->set('imports.dokploy.handoff_certificates', 21);
    expect($plan()['problems'])->toBe([])
        ->and($plan()['warnings'])->toContain('ServerOS’s proxy gets a new Let’s Encrypt certificate for each HTTPS domain (21 under example.com). Let’s Encrypt gives at most 50 a week for one registered domain, and a handoff that fails and is tried again asks again for the ones it didn’t get, which uses more of them.');
});

test('a domain that answers with a server error isn’t served, though one asking for a login or not found is', function () {
    $run = function (string $wget, array $checks, int $seconds, ?string $dates = null) {
        $dir = sys_get_temp_dir().'/verify-'.Str::random(8);
        mkdir("{$dir}/bin", 0777, true);
        file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nfor url; do :; done\necho \"\$url\" >> \"\$DIR/calls\"\n".$wget);
        file_put_contents("{$dir}/bin/sleep", "#!/bin/sh\nexit 0\n");
        // The clock, when given: each look at it a little later.
        if ($dates !== null) {
            file_put_contents("{$dir}/dates", $dates);
            file_put_contents("{$dir}/bin/date", "#!/bin/sh\nhead -n 1 \"\$DIR/dates\"\nsed -i 1d \"\$DIR/dates\"\n");
            chmod("{$dir}/bin/date", 0755);
        }
        chmod("{$dir}/bin/wget", 0755);
        chmod("{$dir}/bin/sleep", 0755);
        touch("{$dir}/calls");
        $command = str_replace('/etc/hosts', "{$dir}/hosts", DokployHandoff::verifyCommand($checks, $seconds));
        exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' DIR='.escapeshellarg($dir).' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);
        $calls = array_values(array_filter(explode("\n", (string) file_get_contents("{$dir}/calls"))));
        exec('rm -rf '.escapeshellarg($dir));

        return [$code, $out, $calls];
    };

    // As busybox's wget says each: the app behind the proxy is down (502, 503, 504), or it answers, if only to say no.
    [$code, $out] = $run(<<<'SH'
        case "$url" in
          *bad.example.com/) echo 'wget: server returned error: HTTP/1.1 502 Bad Gateway' >&2;;
          *busy.example.com/) echo 'wget: server returned error: HTTP/1.1 503 Service Unavailable' >&2;;
          *slow.example.com/) echo 'wget: server returned error: HTTP/1.0 504 Gateway Timeout' >&2;;
          *login.example.com/) echo 'wget: server returned error: HTTP/1.1 401 Unauthorized' >&2;;
          *private.example.com/) echo 'wget: server returned error: HTTP/1.1 403 Forbidden' >&2;;
          *missing.example.com/) echo 'wget: server returned error: HTTP/1.1 404 Not Found' >&2;;
        esac
        exit 1
        SH, [['https', 'bad.example.com'], ['https', 'busy.example.com'], ['http', 'slow.example.com'], ['https', 'login.example.com'], ['https', 'private.example.com'], ['http', 'missing.example.com']], 0);
    expect($code)->toBe(1)
        ->and($out)->toBe(['unserved bad.example.com error', 'unserved busy.example.com error', 'unserved slow.example.com error']);

    // A server error is asked again until its time is up: an app still starting behind the proxy gets there.
    [$code, $out, $calls] = $run(<<<'SH'
        [ "$(wc -l < "$DIR/calls")" -ge 2 ] && exit 0
        echo 'wget: server returned error: HTTP/1.1 502 Bad Gateway' >&2
        exit 1
        SH, [['https', 'shop.example.com']], 30, "1000\n1005\n1010\n");
    expect($code)->toBe(0)->and($out)->toBe([])->and($calls)->toBe(['https://shop.example.com/', 'https://shop.example.com/']);
});

test('a domain that answers from ServerOS’s proxy with a server error gives the ports back, and says so', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffVerifying($workspace, $import);
    $verify = $import->fresh()->handoff_job_id;
    DaemonJob::query()->whereKey($verify)->update(['error' => json_encode(['message' => 'health check failed', 'output_tail' => [
        "serveros-dokploy-handoff-{$import->id}-handoff-1: unserved shop.example.com error",
    ]])]);
    finishHandoffJob($verify, 'failed');

    expect($import->fresh())->handoff_state->toBe('restoring')
        ->and($import->fresh()->handoff_note)->toBe("These domains didn’t answer from ServerOS’s proxy, so Dokploy’s Traefik has the ports again:\nshop.example.com: a server error (5xx), so the app behind it isn’t answering");
});

test('the page’s look every few seconds reads nothing it read from Dokploy, and works out no plan', function () {
    [$workspace, , $import] = dokployHandoffImport();
    // Counts each read of what's stored encrypted, the import's snapshot among it.
    $encrypter = new class((string) app('encrypter')->getKey(), (string) config('app.cipher')) extends Encrypter
    {
        public int $reads = 0;

        public function decrypt($payload, $unserialize = true)
        {
            $this->reads++;

            return parent::decrypt($payload, $unserialize);
        }
    };
    Model::encryptUsing($encrypter);
    $handoffProps = ['handable', 'handoffProblems', 'handoffWarnings', 'handoffMinutes'];

    try {
        $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(function ($page) use ($encrypter, $handoffProps) {
            $page->where('polled', ImportController::POLLED)->hasAll($handoffProps);
            // A look while something runs: the import, and each move. Nothing read from Dokploy is read, so neither plan runs.
            $encrypter->reads = 0;
            $page->reloadOnly(ImportController::POLLED, fn ($reload) => $reload->missingAll([...$handoffProps, 'switchable', 'routes', 'preview']));
            expect($encrypter->reads)->toBe(0);
            // Once a state changes, the page asks for those again, and they're worked out then.
            $page->reloadOnly(['handoffProblems', 'switchable'], fn ($reload) => $reload->where('handoffProblems', []));
            expect($encrypter->reads)->toBeGreaterThan(0);
        });
    } finally {
        Model::encryptUsing(null);
    }
});

/**
 * Joins the moved apps to Dokploy's network as a switch does: each app's deploy before was on a network of its own, and the
 * switch's deploy is on Dokploy's, with what it had kept on its item.
 *
 * @return array<string, array<string, mixed>> each joined app's deploy, by service
 */
function handoffJoined(Import $import, Machine $machine): array
{
    DaemonJob::query()->where('service', 'storefront')->get()->each(function (DaemonJob $job) {
        $spec = $job->command['job'];
        unset($spec['network']);
        $job->forceFill(['command' => ['job' => $spec]])->save();
    });
    DaemonJob::query()->update(['created_at' => now()->subMinutes(2)]);
    $joined = [];
    foreach (app(DokploySwitch::class)->targets($import->fresh(), $machine) as $target) {
        $service = (string) $target['item']->service;
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $import->user_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => $target['rejoin']]]);
        DaemonJob::query()->whereKey($job->id)->update(['created_at' => now()->subMinute()]);
        // As a switch leaves them: routed, which is what keeps them on Dokploy's network while Traefik serves their domains.
        ImportItem::query()->whereKey($target['item']->id)->update(['route_from' => json_encode($target['from']), 'routed' => true]);
        $joined[$service] = $target['rejoin'];
    }

    return $joined;
}

test('the handoff takes the apps off Dokploy’s network, and a hand back puts them back on it where Traefik reaches them', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $joined = handoffJoined($import, $machine);
    expect(array_keys($joined))->toBe(['storefront', 'edge'])
        ->and($joined['storefront']['network'])->toBe('dokploy-network');
    $joinedEdge = Yaml::parse($joined['edge']['files']['compose.yaml']);
    expect($joinedEdge['services']['web']['networks'])->toHaveKey('dokploy-network');

    // Each goes to ServerOS's proxy on the network it had before the switch: nothing of it needs Dokploy's any more.
    handoffVerifying($workspace, $import);
    $deploys = collect(dokployHandoffJobsSent())->where('type', 'deploy')->filter(fn (array $job) => in_array($job['service'], ['storefront', 'edge'], true))->keyBy('service');
    $edge = Yaml::parse($deploys['edge']['files']['compose.yaml']);
    expect($deploys['storefront'])->not->toHaveKey('network')
        ->and($deploys['storefront']['domains'])->toBe(['shop.example.com'])
        ->and($edge['services']['web'])->not->toHaveKey('networks')
        ->and($edge['services']['web']['ports'])->toBe(['127.0.0.1:20000:80'])
        ->and($edge)->not->toHaveKey('networks')
        ->and($deploys['edge']['domains'])->toBe(['edge.example.com']);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('handed');

    // Handed back: before Traefik starts, the restore puts each app's running containers back on its network, under the
    // names its routes use, so the switched domains answer as soon as it has the ports, not once the deploys below are done.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $restore = composeInterpolated(Yaml::parse(collect(dokployHandoffJobsSent())->last()['files']['compose.yaml'])['services']['handoff']['command'][2]);
    $storefront = "for c in $(docker ps -q --filter 'label=com.serveros.app=storefront'); do docker network connect --alias 'storefront' dokploy-network \"\$c\" 2>/dev/null || true; done";
    $edgeWeb = "for c in $(docker ps -q --filter 'label=com.docker.compose.project=serveros-edge' --filter 'label=com.docker.compose.service=web'); do docker network connect --alias '".DokploySwitch::composeAlias($import->id, 'edge', 'web')."' dokploy-network \"\$c\" 2>/dev/null || true; done";
    expect($restore)->toContain($storefront)->toContain($edgeWeb)
        ->and(strpos($restore, $edgeWeb))->toBeLessThan(strpos($restore, 'docker start dokploy-traefik'));
    // Then, once Traefik has the ports, each is deployed on Dokploy's network, under the name its route there uses, and
    // without its domains, which Traefik serves again.
    $sent = count(dokployHandoffJobsSent());
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $back = collect(dokployHandoffJobsSent())->slice($sent)->keyBy('service');
    $edge = Yaml::parse($back['edge']['files']['compose.yaml']);
    expect($import->fresh()->handoff_state)->toBe('restored')
        // And the app behind basic auth, which the switch left alone, without the domain the handoff gave it.
        ->and($back->keys()->all())->toBe(['storefront', 'edge', 'admin'])
        ->and($back['admin'])->toMatchArray(['domains' => [], 'https' => false])
        ->and($back['storefront'])->toMatchArray(['network' => 'dokploy-network', 'domains' => [], 'https' => false, 'image' => 'nginx'])
        ->and($edge['services']['web']['networks'])->toBe($joinedEdge['services']['web']['networks'])
        ->and($edge['networks'])->toBe($joinedEdge['networks'])
        ->and($back['edge']['domains'])->toBe([])
        ->and(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => 'rejoining', 'edge' => 'rejoining', 'admin' => 'rejoining']);

    // One doesn't make it: the import says so, and Hand back tries that one again.
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded');
    finishHandoffJob($items['admin']->handoff_job_id, 'succeeded');
    DaemonJob::query()->whereKey($items['edge']->handoff_job_id)->update(['error' => json_encode(['message' => 'image pull failed'])]);
    finishHandoffJob($items['edge']->handoff_job_id, 'failed');
    expect(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => null, 'edge' => 'unjoined', 'admin' => null])
        ->and($import->fresh()->handoff_note)->toBe("Dokploy’s Traefik has ports 80 and 443 again.\nedge isn’t back on Dokploy’s network, so Dokploy’s Traefik can’t reach it: image pull failed. Hand back again to try again.")
        ->and(Imports::present($import->fresh())['handoff']['rejoin'])->toBeTrue();

    // Turned off meanwhile, that's still there to finish.
    config()->set('imports.dokploy.handoff', false);
    $sent = count(dokployHandoffJobsSent());
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $again = collect(dokployHandoffJobsSent())->slice($sent)->values();
    expect($again->pluck('service')->all())->toBe(['edge'])
        ->and($import->fresh()->handoff_state)->toBe('restored');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    expect(Imports::present($import->fresh())['handoff']['rejoin'])->toBeFalse()
        ->and(ImportItem::query()->whereNotNull('handoff_state')->count())->toBe(0);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertNotFound();
});

test('a workspace whose plan has lapsed can still hand back: the restore goes out, and the apps go back on Dokploy’s network', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffJoined($import, $machine);
    handoffVerifying($workspace, $import);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('handed');

    $workspace->forceFill(['plan' => null, 'billing_interval' => null, 'trial_ends_at' => now()->subDay()])->save();
    $machine = $machine->fresh();
    expect($machine->workspace->isActive())->toBeFalse()
        // Anything else run in a container still needs a plan, and so does a handoff's own step going forward.
        ->and(fn () => app(DaemonJobQueue::class)->queue($machine, $workspace->owner, 'service_exec', ['type' => 'service_exec', 'service' => 'docker:tr1', 'command' => 'true'], 'docker:tr1'))->toThrow(RuntimeException::class, 'needs a plan')
        ->and(DaemonJobQueue::needsPlan($machine, 'deploy', [], DokployHandoff::STEP_TRIGGER))->not->toBeNull();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $restore = DaemonJob::query()->find($import->fresh()->handoff_job_id);
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and($restore)->kind->toBe('deploy')->trigger->toBe(DokployHandoff::STEP_TRIGGER)
        ->and(composeInterpolated(Yaml::parse($restore->command['job']['files']['compose.yaml'])['services']['handoff']['command'][2]))->toContain('docker start dokploy-traefik');

    finishHandoffJob($restore->id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and(DaemonJob::query()->where('kind', 'deploy')->where('trigger', DokployHandoff::BACK)->orderBy('service')->pluck('service')->all())->toBe(['admin', 'edge', 'storefront'])
        ->and(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => 'rejoining', 'edge' => 'rejoining', 'admin' => 'rejoining']);
});

test('turned off, an agent still hands back an import that has something to hand back, and nothing else', function () {
    [$workspace, , $import] = dokployHandoffImport();
    // Another import here that has nothing to hand back.
    $other = Import::query()->forceCreate($import->only(['workspace_id', 'user_id', 'machine_id', 'platform', 'source', 'label', 'status', 'version', 'read_at', 'snapshot']));
    config()->set('imports.dokploy.handoff', false);
    $key = mcpKey($workspace);
    [, $secret] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $tools = fn () => collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name');
    expect($tools())->not->toContain('hand_over_import_ports');

    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now()])->save();
    expect($tools())->toContain('hand_over_import_ports');
    $over = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($over['error'])->toBeTrue()->and($over['text'])->toContain('Only handing back (back: true) is');
    $nothing = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $other->id, 'confirm' => 'old-box', 'back' => true]);
    expect($nothing['error'])->toBeTrue()->and($nothing['text'])->toContain('this import has nothing to hand back')
        ->and($other->fresh()->handoff_state)->toBeNull();

    $this->withHeader('Authorization', "Bearer {$secret}")->postJson("/api/v1/imports/{$import->id}/handoff", ['confirm' => 'old-box'])->assertClientError();
    $this->withHeader('Authorization', "Bearer {$secret}")->postJson("/api/v1/imports/{$import->id}/handoff", ['confirm' => 'old-box', 'back' => true])->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('restoring');

    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        ->and($tools())->not->toContain('hand_over_import_ports');
});

test('an app getting back on Dokploy’s network whose deploy’s word never came is settled by the watchdog, so Hand back tries it again', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffJoined($import, $machine);
    handoffVerifying($workspace, $import);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $items = ImportItem::query()->get()->keyBy('service');
    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and($items->map->handoff_state->all())->toBe(['storefront' => 'rejoining', 'edge' => 'rejoining', 'admin' => 'rejoining']);

    // The storefront's deploy worked, but its word never reached the handoff; the edge's is still on its way.
    DaemonJob::query()->whereKey($items['storefront']->handoff_job_id)->update(['state' => 'succeeded', 'finished_at' => now()]);
    finishHandoffJob($items['admin']->handoff_job_id, 'succeeded');
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => null, 'edge' => 'rejoining', 'admin' => null])
        ->and(Imports::present($import->fresh())['handoff'])->toMatchArray(['rejoin' => false, 'rejoining' => true]);

    // The machine never says how the edge's ended, and its time is up: it's not back, and Hand back offers it again.
    DaemonJob::query()->whereKey($items['edge']->handoff_job_id)->update(['updated_at' => now()->subHours(2)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => null, 'edge' => 'unjoined', 'admin' => null])
        ->and($import->fresh()->handoff_note)->toBe("Dokploy’s Traefik has ports 80 and 443 again.\nedge isn’t back on Dokploy’s network, so Dokploy’s Traefik can’t reach it: old-box never said how its deploy ended. Hand back again to try again.")
        ->and(Imports::present($import->fresh())['handoff'])->toMatchArray(['rejoin' => true, 'rejoining' => false]);
    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->where('summary.handoff.rejoin', true));

    // Its word, coming late, changes nothing, and says nothing more.
    finishHandoffJob($items['edge']->handoff_job_id, 'failed');
    expect(ImportItem::query()->where('service', 'edge')->sole()->handoff_state)->toBe('unjoined')
        ->and(substr_count((string) $import->fresh()->handoff_note, 'edge isn’t back'))->toBe(1);

    // Hand back sends it again.
    $sent = count(dokployHandoffJobsSent());
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(collect(dokployHandoffJobsSent())->slice($sent)->pluck('service')->all())->toBe(['edge'])
        ->and(ImportItem::query()->where('service', 'edge')->sole()->handoff_state)->toBe('rejoining');
});

test('an app getting back on Dokploy’s network with no deploy linked is settled once it’s been quiet as long as a stuck handoff', function () {
    [, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'restored', 'handoff_note' => 'Dokploy’s Traefik has ports 80 and 443 again.'])->save();
    ImportItem::query()->where('service', 'edge')->update(['handoff_state' => 'rejoining', 'handoff_job_id' => null]);

    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(ImportItem::query()->where('service', 'edge')->sole()->handoff_state)->toBe('rejoining');

    ImportItem::query()->where('service', 'edge')->update(['updated_at' => now()->subMinutes(6)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(ImportItem::query()->where('service', 'edge')->sole()->handoff_state)->toBe('unjoined')
        ->and(Imports::present($import->fresh())['handoff']['rejoin'])->toBeTrue();
});

test('the dashboard’s address on an IPv6 machine is in brackets wherever it’s a link', function () {
    [, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['ip_address' => '2a02:c207:2356:6801::1'])->save();
    $warning = fn () => app(DokployHandoff::class)->plan($import->fresh(), $machine->fresh())['warnings'][0];

    expect($warning())->toBe('Dokploy’s own page at dokploy.example.com goes offline with its Traefik. Reach it at http://[2a02:c207:2356:6801::1]:3000 while ServerOS’s proxy has the ports.');
    $import->forceFill(['source' => 'file', 'label' => 'shop.json.enc'])->save();
    expect($warning())->toBe('While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://[2a02:c207:2356:6801::1]:3000.');
    // A name, as it is.
    $machine->forceFill(['ip_address' => ''])->save();
    expect($warning())->toBe('While ServerOS’s proxy has the ports, Dokploy’s dashboard is at http://old-box:3000.');
});

test('a domain disabled in Dokploy stays off: the handoff gives it to no app, and an app with only those doesn’t count', function () {
    [$workspace, $machine, $import] = dokployHandoffImport([
        // Never moved, and nothing to serve: Traefik doesn't route it.
        ['kind' => 'application', 'applicationId' => 'legacy', 'environmentId' => 'env', 'name' => 'legacy', 'appName' => 'shop-legacy-1', 'sourceType' => 'docker', 'dockerImage' => 'nginx',
            'domains' => [['host' => 'legacy.example.com', 'port' => 80, 'https' => true, 'enabled' => false]]],
    ]);
    // One of the storefront's, on another port, off in Dokploy, with no DNS record left.
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'][0]['domains'][] = ['host' => 'old.example.com', 'path' => '/', 'port' => 8080, 'https' => true, 'service' => null, 'enabled' => false];
    $import->forceFill(['snapshot' => $snapshot])->save();
    handoffDns(['old.example.com' => [], 'legacy.example.com' => []]);

    $plan = app(DokployHandoff::class)->plan($import->fresh(), $machine);
    expect($plan['problems'])->toBe([])
        ->and(collect($plan['targets'])->pluck('domains', 'name')->all())->toBe(['storefront' => ['shop.example.com'], 'edge' => ['edge.example.com'], 'admin' => ['admin.example.com']]);

    // Traefik serves only what's on (its routers have no disabled domain), so nothing it serves is unknown, and the storefront
    // gets back only its domain that's on.
    handoffStopped($workspace, $import);
    $storefront = collect(dokployHandoffJobsSent())->where('service', 'storefront')->sole();
    expect($import->fresh()->handoff_state)->toBe('routing')
        ->and($storefront)->toMatchArray(['domains' => ['shop.example.com'], 'https' => true, 'port' => 3000]);
});

/**
 * A moved database of Dokploy's in the handoff import's snapshot, in the shop's project or one of its own ($project), and
 * its item.
 *
 * @param  array<string, mixed>  $data  the item's data_state and data_at
 */
function handoffMovedDatabase(Import $import, string $name, string $appName, array $data, ?string $project = null): ImportItem
{
    $snapshot = $import->fresh()->snapshot;
    $service = [...$snapshot['projects'][0]['environments'][0]['services'][0], 'kind' => 'postgres', 'id' => $name, 'name' => $name, 'appName' => $appName, 'env' => '', 'domains' => []];
    if ($project === null) {
        $snapshot['projects'][0]['environments'][0]['services'][] = $service;
    } else {
        $snapshot['projects'][] = ['id' => $project, 'name' => $project, 'env' => '', 'tags' => [], 'environments' => [['id' => "{$project}-env", 'name' => 'production', 'env' => '', 'services' => [$service]]]];
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    return ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => "postgres:{$name}", 'service' => $name, 'state' => ImportItem::DONE, ...$data]);
}

test('an app behind basic auth hands over only once each moved database it may use has its data copied, as a switch asks, and again right before Traefik stops', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // The switched apps' domains are on ServerOS: their databases take the writes there already. The app behind basic auth
    // never switched, and uses a database of another project, copied a day ago.
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['routed' => true]);
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'][2]['env'] = 'DATABASE_URL=postgres://boss:pw@admin-db-1a1a1a:5432/admin';
    $import->forceFill(['snapshot' => $snapshot])->save();
    $db = handoffMovedDatabase($import, 'admin-db', 'admin-db-1a1a1a', ['data_state' => 'copied', 'data_at' => now()->subDay()], project: 'back-office');
    $url = $workspace->url()."/imports/{$import->id}/handoff";

    $this->actingAs($workspace->owner)->post($url)
        ->assertSessionHasErrors(['import' => 'Copy the data of admin-db first. Some domains are on ServerOS now, so switch them back, copy the data, then switch and hand the ports over again.']);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // Copied in time to start, but it counts for no longer by the time Traefik has answered: nothing stops.
    $db->forceFill(['data_at' => now()->subMinutes(29)])->save();
    $this->actingAs($workspace->owner)->post($url)->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');
    $this->travel(2)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $sent = count(dokployHandoffJobsSent());
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')
        ->handoff_note->toBe('Copy the data of admin-db first. Some domains are on ServerOS now, so switch them back, copy the data, then switch and hand the ports over again.')
        ->handed_at->toBeNull()
        ->and(count(dokployHandoffJobsSent()))->toBe($sent);

    // Copied in time: Traefik stops.
    $db->forceFill(['data_at' => now()->subMinutes(5)])->save();
    $this->actingAs($workspace->owner)->post($url)->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh()->handoff_state)->toBe('freeing');
});

test('apps a switch holds back for a copy don’t hand over without one', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // Never switched: each app with a domain waits for the shop's database, so there's nothing a switch would send.
    $import->forceFill(['switch_state' => null, 'switched_at' => null])->save();
    $db = handoffMovedDatabase($import, 'shop-db', 'shop-db-6rlc1x', ['data_state' => 'copied', 'data_at' => now()->subMinutes(31)]);
    expect(app(DokploySwitch::class)->plan($import->fresh(), $machine)['waiting'])->toBe(['application:store', 'compose:edge']);
    $url = $workspace->url()."/imports/{$import->id}/handoff";

    $this->actingAs($workspace->owner)->post($url)
        ->assertSessionHasErrors(['import' => 'Copy the data of shop-db first, then hand the ports over. Dokploy’s apps take writes until then, so a copy counts for 30 minutes.']);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // Copied: admin, behind basic auth, stays on Dokploy when the domains switch and may use shop-db too, so the switch holds
    // the shop's apps with it, and there's nothing to switch first. The handoff gives all three their domains at once.
    $db->forceFill(['data_at' => now()->subMinutes(5)])->save();
    expect(app(DokploySwitch::class)->plan($import->fresh(), $machine))->targets->toBe([])->waiting->toBe([])
        ->held->toHaveKeys(['application:admin', 'application:store', 'compose:edge']);
    $this->actingAs($workspace->owner)->post($url)->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');
});

test('the page’s look every few seconds says while apps a hand back sent are getting back on Dokploy’s network', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'restored', 'handoff_note' => 'Dokploy’s Traefik has ports 80 and 443 again.'])->save();
    $items = ImportItem::query()->get()->keyBy('service');
    $items['storefront']->forceFill(['handoff_state' => 'rejoining'])->save();
    $items['edge']->forceFill(['handoff_state' => 'rejoining'])->save();
    $look = fn (callable $then) => $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")
        ->assertInertia(fn ($page) => $page->reloadOnly(ImportController::POLLED, $then));

    // Handed back, with both on their way: the page keeps looking, though nothing it shows as running is.
    $look(fn ($reload) => $reload->where('summary.handoff.state', 'restored')->where('summary.handoff.rejoining', true)->where('summary.handoff.rejoin', false));
    // One is back, one didn't make it: the look shows Hand back again, and stops.
    $items['storefront']->forceFill(['handoff_state' => null])->save();
    $items['edge']->forceFill(['handoff_state' => 'unjoined'])->save();
    $look(fn ($reload) => $reload->where('summary.handoff.rejoining', false)->where('summary.handoff.rejoin', true));
});

test('a router that sends its domains to one app with another app’s login stops the handoff, and an app with its own login still hands over', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    $routers = json_decode(dokployRouters(), true);
    // The admin's router with its own login: carried over with it.
    $routers[3]['middlewares'] = ['auth-shop-admin-1@file'];
    $own = traefikAnswer(json_encode($routers));
    expect($handoff->traefikProblems($import, $own)['problems'])->toBe([]);

    // The storefront, which has no login of its own, behind the admin's, and the Compose app too: each would be left open.
    $routers[2]['middlewares'] = ['redirect-to-https@file', 'auth-shop-admin-1@file'];
    $routers[4]['middlewares'] = ['auth-shop-admin-1@file'];
    $shared = traefikAnswer(json_encode($routers));
    expect($handoff->traefikProblems($import, $shared)['problems'])->toBe([
        'shop.example.com: the router shop-storefront-1-router-websecure@file sends them to storefront with the login of admin. ServerOS’s proxy gives each app only its own login, so storefront would be left open. Give storefront a login of its own in Dokploy, then hand over again.',
        'edge.example.com: the router shop-edge-1-web-router@docker sends them to edge with the login of admin. ServerOS’s proxy gives each app only its own login, so edge would be left open. Give edge a login of its own in Dokploy, then hand over again.',
    ]);

    // On the machine: Traefik isn't stopped, and no app is deployed.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [$shared]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('sends them to storefront with the login of admin')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);

    // Each login on its own app's router only: it goes ahead.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [$own]);
    expect($import->fresh()->handoff_state)->toBe('freeing');
});

test('TLS options ServerOS’s proxy wouldn’t carry over, such as client certificates, stop the handoff before anything changes', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $handoff = app(DokployHandoff::class);
    $answer = function (array $tls, string $tlsoptions = '') {
        $routers = json_decode(dokployRouters(), true);
        $routers[2]['tls'] = $tls;

        return traefikAnswer(json_encode($routers), tlsoptions: $tlsoptions);
    };

    // None, or Traefik's defaults as they come: ServerOS's proxy serves it as Traefik does.
    expect($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt']))['problems'])->toBe([])
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt', 'options' => 'default']))['problems'])->toBe([])
        // Other sets in the file settings that no moved router uses don't matter.
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt'], "tlsoption modern\n"))['problems'])->toBe([])
        // A set of its own, such as one asking for client certificates.
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt', 'options' => 'mtls@file'], "tlsoption mtls\n"))['problems'])->toBe([
            'shop.example.com: the router shop-storefront-1-router-websecure@file uses the TLS options mtls@file (client certificates, TLS versions or ciphers), which ServerOS’s proxy wouldn’t carry over, so the app could be reached without them. Take them off in Dokploy, then hand over again.',
        ])
        // Traefik's defaults, changed in its file settings.
        ->and($handoff->traefikProblems($import, $answer(['certResolver' => 'letsencrypt'], "tlsoption default\n"))['problems'])->toBe([
            'shop.example.com: the router shop-storefront-1-router-websecure@file uses Traefik’s default TLS options, which its settings change (client certificates, TLS versions or ciphers). ServerOS’s proxy wouldn’t carry them over, so the app could be reached without them. Take them out of Traefik’s settings in Dokploy, then hand over again.',
        ])
        // An answer without the TLS options sets isn't all of it.
        ->and($handoff->traefikProblems($import, "http:\n".dokployRouters()."\ntcp:\n[]\nudp:\n[]\nservices:\n".dokployServices()."\nresolvers:\nresolver letsencrypt http\n"))->toBeNull();

    // On the machine: Traefik isn't stopped.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff");
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [$answer(['certResolver' => 'letsencrypt', 'options' => 'mtls@file'])]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('uses the TLS options mtls@file')
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);
});

test('the TLS options sets in Dokploy’s file settings are read by name only, from YAML and TOML', function () {
    [, , $import] = dokployHandoffImport();
    $dir = sys_get_temp_dir().'/tlsoptions-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    mkdir("{$dir}/dynamic/apps", 0777, true);
    file_put_contents("{$dir}/dynamic/middlewares.yml", "http:\n  middlewares:\n    auth-shop-admin-1:\n      basicAuth:\n        users:\n          - boss:hash\n");
    file_put_contents("{$dir}/dynamic/apps/tls.yml", "tls:\n  certificates:\n    - certFile: /certs/a.pem\n  options:\n    default:\n      minVersion: VersionTLS12\n    \"mtls\": # client certificates\n      clientAuth:\n        caFiles:\n          - /certs/ca.pem\n        clientAuthType: RequireAndVerifyClientCert\n  stores:\n    default: {}\n");
    file_put_contents("{$dir}/dynamic/modern.toml", "[tls.options]\n  [tls.options.modern]\n  minVersion = \"VersionTLS13\"\n  [tls.options.modern.clientAuth]\n");
    file_put_contents("{$dir}/bin/wget", "#!/bin/sh\nprintf '[]' > /tmp/serveros-traefik.json\n");
    chmod("{$dir}/bin/wget", 0755);
    $command = str_replace('/etc/dokploy/traefik/dynamic', "{$dir}/dynamic", DokployHandoff::routersCommand());
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' sh -c '.escapeshellarg($command).' 2>&1', $out, $code);
    exec('rm -rf '.escapeshellarg($dir));
    $output = implode("\n", array_map('trim', $out));
    $start = (int) strpos($output, 'tlsoptions:') + strlen('tlsoptions:');
    $found = array_values(array_unique(array_filter(explode("\n", trim(substr($output, $start, (int) strpos($output, 'resolvers:') - $start))))));
    sort($found);

    // Each set's name, and nothing a set holds.
    expect($code)->toBe(0)
        ->and($found)->toBe(['tlsoption default', 'tlsoption modern', 'tlsoption mtls'])
        ->and($output)->not->toContain('ca.pem')->not->toContain('boss:hash');
    // As the job's log brings it back, Traefik's default set changed there stops the handoff.
    $routers = json_decode(dokployRouters(), true);
    $routers[2]['tls'] = ['certResolver' => 'letsencrypt'];
    expect(app(DokployHandoff::class)->traefikProblems($import, traefikAnswer(json_encode($routers), tlsoptions: implode("\n", $found)))['problems'])
        ->toHaveCount(1)->each->toContain('uses Traefik’s default TLS options');
});

/** An import of only the app behind basic auth, which doesn't switch, on a machine whose Traefik ServerOS doesn't run yet. */
function handoffBasicAuthOnly(Import $import, Machine $machine): void
{
    ImportItem::query()->whereIn('service', ['storefront', 'edge'])->update(['state' => ImportItem::FAILED]);
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][0]['services'] = array_values(array_filter($snapshot['projects'][0]['environments'][0]['services'], fn ($s) => $s['name'] === 'admin'));
    $import->forceFill(['snapshot' => $snapshot, 'switch_state' => null, 'switched_at' => null])->save();
    handoffTraefikManaged($machine, false);
}

/** Traefik as the machine reports it: the gateway marks it so as soon as an adopt, or an unadopt, succeeds. */
function handoffTraefikManaged(Machine $machine, bool $managed): void
{
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:tr1', 'name' => 'dokploy-traefik', 'status' => 'running', 'details' => ['restart_policy' => 'always', ...($managed ? ['managed' => 'true'] : [])]]]]])->save();
}

/** The machine's word that it let go of Traefik, as the gateway brings it. */
function handoffUnadopted(Machine $machine, DaemonJob $job): void
{
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    handoffTraefikManaged($machine, false);
    app(DokploySwitch::class)->jobFinished($job->fresh());
}

test('Traefik the handoff took over to ask it is let go of once the check fails, not while a switch still uses it, and the import isn’t discarded until it is', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffBasicAuthOnly($import, $machine);
    // Another import's domains are switched on the same machine: its routes in Traefik still need it.
    $switched = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id, 'platform' => 'dokploy',
        'source' => 'api', 'label' => 'https://other.example.com', 'status' => Import::READY, 'switch_state' => 'switched', 'switched_at' => now()]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    $adopt = DaemonJob::query()->where('kind', 'adopt')->sole();
    handoffTraefikManaged($machine, true);
    finishHandoffJob($adopt->id, 'succeeded');
    expect($import->fresh()->switch_adopted)->toBeTrue()
        ->and($import->fresh()->handoff_facts)->not->toHaveKey('adopt');

    // Traefik serves domains no moved app has: the check fails, but the switch still needs Traefik, so it's kept.
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh()->handoff_state)->toBe('failed')
        ->and(collect(dokployHandoffJobsSent())->pluck('type')->all())->not->toContain('unadopt')
        ->and($import->fresh()->switch_adopted)->toBeTrue();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'ServerOS hasn’t let go of Dokploy’s Traefik yet. It does once no domains on the machine are switched. Discard it after that.']);

    // Switched back: imports:tidy lets it go, and it's held until the machine says it did.
    $switched->forceFill(['switch_state' => 'reverted', 'switched_at' => null])->save();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'unadopt', 'service' => 'docker:tr1'])
        ->and($import->fresh()->switch_adopted)->toBeTrue();
    handoffUnadopted($machine, DaemonJob::query()->where('kind', 'unadopt')->sole());
    expect($import->fresh()->switch_adopted)->toBeFalse();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertSessionHasNoErrors();
    expect(Import::query()->find($import->id))->toBeNull();
});

test('with no switch on the machine, Traefik the handoff took over is let go of as soon as the check fails', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffBasicAuthOnly($import, $machine);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    handoffTraefikManaged($machine, true);
    finishHandoffJob(DaemonJob::query()->where('kind', 'adopt')->sole()->id, 'succeeded');
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);

    expect($import->fresh()->handoff_state)->toBe('failed')
        ->and(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'unadopt', 'service' => 'docker:tr1']);
});

test('a take-over of Traefik that finishes after the check was stopped lets Traefik go, rather than ask it', function (string $state) {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffBasicAuthOnly($import, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    $adopt = DaemonJob::query()->where('kind', 'adopt')->sole();
    expect(app(DokployHandoff::class)->back($import->fresh(), $workspace->owner))->toBe('cancelled');

    // It may still take: the import holds on until it's over.
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'ServerOS is taking over Dokploy’s Traefik to ask it what it serves, and lets go of it after. Discard it once that’s done.']);

    if ($state === 'succeeded') {
        handoffTraefikManaged($machine, true);
    }
    finishHandoffJob($adopt->id, $state);
    $types = collect(dokployHandoffJobsSent())->pluck('type')->all();
    expect($import->fresh())->handoff_state->toBe('restored')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_facts)->not->toHaveKey('adopt')
        ->and($types)->not->toContain('service_exec')
        ->and($import->fresh()->switch_adopted)->toBe($state === 'succeeded')
        ->and($types)->toBe($state === 'succeeded' ? ['adopt', 'unadopt'] : ['adopt']);
})->with(['took' => 'succeeded', 'didn’t take' => 'failed']);

test('Traefik the handoff took over is let go of once a hand back gives it the ports again', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffBasicAuthOnly($import, $machine);
    handoffTraefikManaged($machine, true);
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now(), 'switch_adopted' => true])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(collect(dokployHandoffJobsSent())->pluck('type')->all())->toBe(['deploy']);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');

    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'unadopt', 'service' => 'docker:tr1']);
});

test('a take-over of Traefik whose word never comes is settled by the watchdog, and let go of when the machine reports it took', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffBasicAuthOnly($import, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    app(DokployHandoff::class)->back($import->fresh(), $workspace->owner);

    // Still on its way: left alone.
    app(DokployHandoff::class)->watch();
    expect($import->fresh()->handoff_facts)->toHaveKey('adopt');

    // Quiet for hours, while the machine reports Traefik as ServerOS's.
    $this->travel(3)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    handoffTraefikManaged($machine, true);
    app(DokployHandoff::class)->watch();
    expect($import->fresh()->handoff_facts)->not->toHaveKey('adopt')
        ->and($import->fresh()->switch_adopted)->toBeTrue()
        ->and(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'unadopt', 'service' => 'docker:tr1']);
});

test('a step’s name is the handoff’s only where a handoff sent one', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $workspace->forceFill(['plan' => Plan::Pro, 'trial_ends_at' => null])->save();
    $other = Machine::factory()->for($workspace)->create(['name' => 'new-box']);
    $other->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'facts' => ['docker_version' => '28.5.0']])->save();
    $named = "dokploy-handoff-{$import->id}";
    $spec = fn (string $service) => ['type' => 'deploy', 'service' => $service, 'repo' => 'https://github.com/acme/shop', 'port' => 80, 'domains' => [], 'commit' => str_repeat('d', 40)];
    $queue = app(DaemonJobQueue::class);

    // On a machine no import uses, it's anyone's: an app named so deploys, and is retried and rolled back like any other.
    $mine = $queue->deploy($other, $workspace->owner, $spec($named));
    expect(collect(dokployHandoffJobsSent())->pluck('service')->all())->toBe([$named]);
    $mine->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    expect($mine->fresh()->isRetryable())->toBeTrue();
    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$other->id}/jobs/{$mine->id}/retry")->assertSuccessful();
    DaemonJob::query()->where('machine_id', $other->id)->update(['state' => 'succeeded', 'finished_at' => now()]);
    expect(AppVersions::for($other, $named))->not->toBe([]);
    // So is the name of an import that isn't on the machine, on the import's machine.
    $queue->deploy($machine, $workspace->owner, $spec('dokploy-handoff-'.($import->id + 1)));
    expect(collect(dokployHandoffJobsSent())->pluck('service')->all())->toBe([$named, $named, 'dokploy-handoff-'.($import->id + 1)]);

    // Where the import's handoff sent a step, its step's name is the handoff's.
    $step = $queue->deployHandoffStep($machine, $workspace->owner, $spec($named));
    $step->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    expect(fn () => $queue->deploy($machine, $workspace->owner, $spec($named)))->toThrow(RuntimeException::class, 'This step belongs to a Dokploy import’s handoff.');

    // And stays so once the import is discarded.
    $import->items()->delete();
    $import->delete();
    expect($step->fresh()->isRetryable())->toBeFalse()
        ->and(fn () => $queue->deploy($machine, $workspace->owner, $spec($named)))->toThrow(RuntimeException::class, 'This step belongs to a Dokploy import’s handoff.');

    // Only a step's container is tidied away, never an app of someone's own named so.
    $container = fn (string $key) => ['key' => $key, 'name' => "serveros-{$named}-web-1", 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$named}"]];
    $other->forceFill(['inventory' => ['services' => [$container('docker:m1')]]])->save();
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'], $container('docker:h1')]]])->save();
    expect(app(DokployHandoff::class)->tidy($other))->toBe(0)
        ->and(app(DokployHandoff::class)->tidy($machine))->toBe(1)
        ->and(collect(dokployHandoffJobsSent())->where('type', 'service_remove')->pluck('service')->values()->all())->toBe(['docker:h1']);
});

test('an app of someone’s own named like a step, on the machine of an import whose handoff never sent one, is theirs: deployed, retried, rolled back, and never tidied away', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $named = "dokploy-handoff-{$import->id}";
    $spec = fn (string $commit) => ['type' => 'deploy', 'service' => $named, 'repo' => 'https://github.com/acme/shop', 'port' => 8080, 'domains' => [], 'commit' => str_repeat($commit, 40)];
    $queue = app(DaemonJobQueue::class);

    // It deploys like any app, twice, and the second fails: it's retried, and the first is a version to go back to.
    $first = $queue->deploy($machine, $workspace->owner, $spec('d'));
    $first->forceFill(['state' => 'succeeded', 'finished_at' => now()->subMinute()])->save();
    $second = $queue->deploy($machine, $workspace->owner, $spec('e'));
    $second->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    expect($second->fresh()->isRetryable())->toBeTrue()
        ->and(AppVersions::for($machine, $named))->toHaveCount(1);
    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/jobs/{$second->id}/retry")->assertSuccessful();
    DaemonJob::query()->whereKeyNot($first->id)->where('service', $named)->update(['state' => 'succeeded', 'finished_at' => now()]);
    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/apps/{$named}/rollback", ['commit' => str_repeat('d', 40), 'confirm' => $named])->assertSuccessful();

    // The machine reports its container: it's left alone.
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'],
        ['key' => 'docker:m1', 'name' => "serveros-{$named}-web-1", 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$named}"]]]]])->save();
    expect(app(DokployHandoff::class)->tidy($machine))->toBe(0)
        ->and(collect(dokployHandoffJobsSent())->where('type', 'service_remove')->all())->toBe([])
        ->and(DokployHandoff::isStep($machine, $named))->toBeFalse();
});

test('a handoff never sends its steps under the name of an app of someone’s own: it doesn’t start, or stops before Traefik does, saying so', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $named = "dokploy-handoff-{$import->id}";
    $said = "An app on old-box is named {$named}, the name the handoff’s one-off steps run as, so ServerOS won’t send them there. Remove that app, or deploy it under another name, then hand the ports over.";
    $traefik = $machine->inventory['services'];
    $own = fn () => $machine->forceFill(['inventory' => ['services' => [...$traefik,
        ['key' => 'docker:m1', 'name' => "serveros-{$named}-web-1", 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$named}"]]]]])->save();
    $own();

    // The page says so, and it doesn't start.
    expect(app(DokployHandoff::class)->plan($import, $machine)['problems'])->toBe([$said]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasErrors(['import' => $said]);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // Deployed while Traefik is asked: the handoff stops there, Traefik isn't stopped, and nothing goes out under its name.
    $machine->forceFill(['inventory' => ['services' => $traefik]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    $own();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    expect($import->fresh())->handoff_state->toBe('failed')->handed_at->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe($said)
        ->and(DaemonJob::query()->where('trigger', DokployHandoff::STEP_TRIGGER)->exists())->toBeFalse()
        ->and(collect(dokployHandoffJobsSent())->where('type', 'deploy')->all())->toBe([]);

    // And a step never goes out over it, however it's asked for.
    $step = new ReflectionMethod(DokployHandoff::class, 'runHelper');
    expect(fn () => $step->invoke(app(DokployHandoff::class), $machine, $workspace->owner, ['type' => 'deploy', 'service' => $named]))->toThrow(RuntimeException::class, $said)
        ->and(DaemonJob::query()->where('trigger', DokployHandoff::STEP_TRIGGER)->exists())->toBeFalse();
});

/**
 * Runs the stop's note of the proxy against a stand-in systemctl, as the
 * machine's shell gets it, then whatever follows it.
 *
 * @return array{code: int, output: string, note: string|null}
 */
function runProxyNote(string $enabled, string $active, bool $writable = true): array
{
    $dir = sys_get_temp_dir().'/note-'.Str::random(8);
    mkdir("{$dir}/bin", 0777, true);
    // Not installed: is-enabled says nothing on stdout, as older systemd does.
    file_put_contents("{$dir}/bin/nsenter", "#!/bin/sh\ncase \"\$*\" in *is-enabled*) [ -n \"\$EN\" ] && echo \"\$EN\"; [ \"\$EN\" = enabled ];; *is-active*) echo \"\$AC\"; [ \"\$AC\" = active ];; esac\n");
    chmod("{$dir}/bin/nsenter", 0755);
    $note = $writable ? "{$dir}/was" : "{$dir}/missing/was";
    exec('env PATH='.escapeshellarg("{$dir}/bin:".getenv('PATH')).' EN='.escapeshellarg($enabled).' AC='.escapeshellarg($active)
        .' sh -c '.escapeshellarg(composeInterpolated(DokployHandoff::composeCommand(DokployHandoff::noteProxy('caddy', $note).' && echo next'))).' 2>&1', $out, $code);
    $was = is_file($note) ? (string) file_get_contents($note) : null;
    exec('rm -rf '.escapeshellarg($dir));

    return ['code' => $code, 'output' => implode("\n", $out), 'note' => $was];
}

test('the stop notes how the machine’s proxy is before it changes anything, and stops nothing when it can’t', function () {
    expect(runProxyNote('enabled', 'failed'))->toBe(['code' => 0, 'output' => 'next', 'note' => "enabled failed\n"])
        ->and(runProxyNote('disabled', 'inactive')['note'])->toBe("disabled inactive\n")
        ->and(runProxyNote('', 'inactive')['note'])->toBe("none inactive\n");
    // Nowhere to note it: the stop goes no further.
    expect(runProxyNote('enabled', 'active', writable: false))
        ->toMatchArray(['code' => 1, 'note' => null])
        ->and(runProxyNote('enabled', 'active', writable: false)['output'])->toEndWith('ServerOS couldn’t note how the machine’s proxy was, so Dokploy’s Traefik wasn’t stopped.');
});

test('a hand back puts the machine’s proxy back as it was before the handoff', function () {
    $systemctl = 'nsenter -t 1 -m -u -i -n -p systemctl';
    $touched = fn (array $run) => array_values(array_filter($run['calls'], fn (string $call) => preg_match('/systemctl (disable|enable|stop|start) /', $call) === 1));
    [$disable, $stop, $start, $enable] = ["{$systemctl} disable --now caddy", "{$systemctl} stop caddy", "{$systemctl} start caddy", "{$systemctl} enable --now caddy"];

    // Not installed before, or not starting with the machine: it's stopped, and doesn't start with the machine again.
    foreach (['none none', 'not-found inactive', 'disabled inactive'] as $was) {
        $run = runRestoreScript('ok', was: $was);
        expect($run['code'])->toBe(0)->and($touched($run))->toBe([$disable]);
    }
    // Starting with the machine (failing while Traefik had the ports, say): only stopped for Traefik, so it still does.
    expect($touched(runRestoreScript('ok', was: 'enabled failed')))->toBe([$stop])
        ->and($touched(runRestoreScript('ok', was: 'enabled inactive')))->toBe([$stop]);
    // Running beside Traefik: started again, once Traefik has the ports, so it can't take them.
    $running = runRestoreScript('ok', was: 'enabled active');
    expect($running['code'])->toBe(0)
        ->and($touched($running))->toBe([$stop, $start])
        ->and(array_slice($running['calls'], -3))->toBe(['docker inspect -f {{.State.Running}} dokploy-traefik', "{$systemctl} is-active --quiet caddy", $start])
        ->and($touched(runRestoreScript('ok', was: 'disabled active')))->toBe([$disable, $start]);
    // No note: the handoff never got as far as the stop, so it changed nothing about the proxy, which is only stopped.
    expect($touched(runRestoreScript('ok', was: null)))->toBe([$stop]);

    // Traefik can't take the ports: the proxy keeps them, and starts with the machine, however it was.
    expect($touched(runRestoreScript('down', was: 'enabled active')))->toBe([$stop, $enable])
        ->and($touched(runRestoreScript('down', was: 'disabled inactive')))->toBe([$disable, $enable]);
});

test('a machine can’t be removed or moved to another workspace while an import has its ports, or is handing them over or back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $why = 'old-box’s ports 80 and 443 are handed over, or being handed over, for the import from https://dokploy.example.com. Hand them back on the import first.';

    foreach ([['handed', now()], ['checking', null], ['restoring', now()], ['failed', now()], ['awaiting', now()]] as [$state, $handed]) {
        $import->forceFill(['handoff_state' => $state, 'handed_at' => $handed])->save();
        // Removed on its page.
        $this->actingAs($workspace->owner)->delete($workspace->url()."/machines/{$machine->id}")
            ->assertRedirect()->assertInertiaFlash('toast.type', 'error')->assertInertiaFlash('toast.message', $why);
        // Moved into a new workspace.
        $this->actingAs($workspace->owner)->post('/workspaces', ['name' => 'Elsewhere', 'machines' => [$machine->id]])->assertSessionHasErrors(['machines' => $why]);
        // By an agent, or over the API, which runs the same tool.
        $removed = mcpCall($workspace, mcpKey($workspace), 'remove_machine', ['machine' => $machine->id, 'confirm' => 'old-box']);
        expect($removed['error'])->toBeTrue()
            ->and($removed['text'])->toContain($why)
            ->and($machine->fresh()?->workspace_id)->toBe($workspace->id);
    }
    expect(Workspace::query()->where('name', 'Elsewhere')->exists())->toBeFalse();

    // A handoff that failed before Traefik was touched keeps nothing, once the domains are switched back too.
    $import->forceFill(['handoff_state' => 'failed', 'handed_at' => null, 'switch_state' => 'reverted', 'switched_at' => null])->save();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/machines/{$machine->id}")->assertRedirect()->assertInertiaFlash('toast.type', 'success');
    expect($machine->fresh())->toBeNull();
});

test('an agent names the machine to hand the ports over, or back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $key = mcpKey($workspace);

    foreach ([[], ['back' => true]] as $back) {
        $none = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, ...$back]);
        expect($none['error'])->toBeTrue()->and($none['text'])->toContain('call again with confirm set to the machine’s name exactly: “old-box”');
        $wrong = mcpCall($workspace, $key, 'hand_over_import_ports', ['import' => $import->id, 'confirm' => 'new-box', ...$back]);
        expect($wrong['error'])->toBeTrue()->and($wrong['text'])->toContain('confirm doesn’t match');
    }
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(collect(dokployHandoffJobsSent())->all())->toBe([])
        ->and(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->firstWhere('name', 'hand_over_import_ports')['inputSchema']['required'])->toBe(['import', 'confirm']);
});

test('the workspace hears when the watchdog stops trying to hand the ports back by itself', function () {
    Notification::fake();
    [$workspace, $machine, $import] = dokployHandoffImport();
    $tries = function (int $restores) use ($import, $machine) {
        Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handed_at' => now()->subHours(2),
            'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => [], 'restores' => $restores]), 'updated_at' => now()->subHour()]);
        $machine->forceFill(['last_seen_at' => now()])->save();
        test()->artisan('imports:watch-handoffs')->assertSuccessful();
    };
    $heard = fn () => Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $alert) => $alert->subject === 'Dokploy’s Traefik may not have ports 80 and 443 on old-box'
        && $alert->lines === [
            'ServerOS tried 6 times to hand the ports back for the import from https://dokploy.example.com, and has stopped trying by itself.',
            'Check the sites still answer. Then open the import and Hand back to try again, or start Dokploy’s Traefik container on the machine.',
        ] && $alert->bad && $alert->url === $workspace->url("/imports/{$import->id}"));

    // A try before the last that doesn't finish says nothing: the watchdog tries again.
    $tries(4);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_state)->toBe('failed');
    Notification::assertNothingSent();

    // The last one: it stops, and says so.
    $tries(5);
    expect($import->fresh()->handoff_note)->toBe('The hand back didn’t finish, so ServerOS is trying again by itself (6 of 6).');
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');
    expect($import->fresh()->handoff_note)->toEndWith('ServerOS tried 6 times by itself, and has stopped. Hand back to try again.');
    $heard();
    // Once: nothing tries again after it.
    $this->travel(2)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);

    // A last try that can't even be sent says so too.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response([], 404)]);
    $tries(5);
    expect($import->fresh()->handoff_state)->toBe('failed');
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 2);
});

/** Hands the ports over, all the way, then back: Traefik has them again, and the apps the hand back sent are on their way. */
function handoffHandedBack(Workspace $workspace, Import $import): void
{
    handoffVerifying($workspace, $import);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    test()->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restored');
}

test('a hand back takes the domains the handoff gave an app behind basic auth off it again, so its database copies again', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // The app behind basic auth never switched: before the handoff, it had no domain on ServerOS.
    expect(Placement::latestDeploy($machine, 'admin')->command['job']['domains'])->toBe([]);
    $sent = count(dokployHandoffJobsSent());
    handoffHandedBack($workspace, $import);

    // The handoff gave it its domain on ServerOS's proxy, which is stopped now: it's deployed again without it, as it was.
    $admin = collect(dokployHandoffJobsSent())->slice($sent)->where('type', 'deploy')->where('service', 'admin')->last();
    expect($admin)->toMatchArray(['domains' => [], 'https' => false, 'image' => 'nginx'])
        ->and(ImportItem::query()->where('service', 'admin')->sole()->handoff_state)->toBe('rejoining');
    foreach (ImportItem::query()->whereNotNull('handoff_job_id')->get() as $item) {
        finishHandoffJob($item->handoff_job_id, 'succeeded');
    }
    expect(ImportItem::query()->whereNotNull('handoff_state')->count())->toBe(0)
        ->and(Imports::present($import->fresh())['handoff']['rejoin'])->toBeFalse()
        ->and(Placement::latestDeploy($machine, 'admin')->command['job']['domains'])->toBe([]);

    // Switched back, its database copies again: no app of it serves from ServerOS with a domain.
    $import->forceFill(['switch_state' => 'reverted', 'switched_at' => null])->save();
    $db = handoffMovedDatabase($import, 'shop-db', 'shop-db-6rlc1x', []);
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'], ['key' => 'docker:db1', 'name' => 'shop-db-6rlc1x.1.abc', 'status' => 'running', 'details' => []]]]])->save();
    expect(app(DokployData::class)->start($import->fresh(), $workspace->owner))->toBe(1)
        ->and($db->fresh()->data_state)->toBe('adopting')
        ->and(collect(dokployHandoffJobsSent())->last())->toMatchArray(['type' => 'adopt', 'service' => 'docker:db1']);
});

test('a hand back that doesn’t get the handoff’s domains off an app behind basic auth says so, and Hand back tries it again', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffHandedBack($workspace, $import);
    $items = ImportItem::query()->get()->keyBy('service');
    finishHandoffJob($items['storefront']->handoff_job_id, 'succeeded');
    finishHandoffJob($items['edge']->handoff_job_id, 'succeeded');

    // Its deploy fails: the import says so, and offers Hand back.
    DaemonJob::query()->whereKey($items['admin']->handoff_job_id)->update(['error' => json_encode(['message' => 'image pull failed'])]);
    finishHandoffJob($items['admin']->handoff_job_id, 'failed');
    expect(ImportItem::query()->where('service', 'admin')->sole()->handoff_state)->toBe('unjoined')
        ->and($import->fresh()->handoff_note)->toBe("Dokploy’s Traefik has ports 80 and 443 again.\nadmin still has the domains the handoff gave it on ServerOS: image pull failed. Hand back again to try again.")
        ->and(Imports::present($import->fresh())['handoff']['rejoin'])->toBeTrue();

    // Hand back sends it again, and only it. The machine never says how that one ended: the watchdog settles it, and Hand
    // back offers it once more.
    $sent = count(dokployHandoffJobsSent());
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $again = collect(dokployHandoffJobsSent())->slice($sent)->values();
    expect($again->pluck('service')->all())->toBe(['admin'])
        ->and($again[0])->toMatchArray(['domains' => [], 'https' => false]);
    DaemonJob::query()->whereKey(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id)->update(['updated_at' => now()->subHours(2)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(ImportItem::query()->where('service', 'admin')->sole()->handoff_state)->toBe('unjoined')
        ->and($import->fresh()->handoff_note)->toContain('admin still has the domains the handoff gave it on ServerOS: old-box never said how its deploy ended.');

    // Its word, coming late, changes nothing; Hand back sends it again, and this time it's back as it was.
    $lost = DaemonJob::query()->where('service', 'admin')->latest()->first();
    finishHandoffJob($lost->id, 'failed');
    expect(ImportItem::query()->where('service', 'admin')->sole()->handoff_state)->toBe('unjoined');
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
    expect(ImportItem::query()->whereNotNull('handoff_state')->count())->toBe(0)
        ->and(Placement::latestDeploy($machine, 'admin')->command['job']['domains'])->toBe([]);
});

test('the watchdog’s own hand back takes the handoff’s domains off the apps too', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffVerifying($workspace, $import);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    // Handed over, and a hand back failed: the watchdog tries it again by itself.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'updated_at' => now()->subHour()]);
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('restoring');

    $sent = count(dokployHandoffJobsSent());
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and(collect(dokployHandoffJobsSent())->slice($sent)->pluck('domains', 'service')->all())->toBe(['storefront' => [], 'edge' => [], 'admin' => []]);
});

test('a handoff doesn’t start while the import is being read again, nor from a plan made before a read that finished meanwhile', function () {
    [$workspace, , $import] = dokployHandoffImport();

    $import->forceFill(['status' => Import::READING])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")
        ->assertSessionHasErrors(['import' => 'Wait until it’s read, then hand the ports over.']);
    expect($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // A read that finishes between the plan and the claim: the claim doesn't take, so nothing goes from the older read.
    $import->forceFill(['status' => Import::READY])->save();
    $planned = $import->fresh();
    Import::query()->whereKey($import->id)->update(['read_at' => now()->addHour()]);
    expect(fn () => app(DokployHandoff::class)->start($planned, $workspace->owner))->toThrow(RuntimeException::class)
        ->and($import->fresh()->handoff_state)->toBeNull()
        ->and(dokployHandoffJobsSent())->toBe([]);

    // As read, it starts.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('checking');
});

test('an import isn’t read again once a handoff has claimed it, even one that began after the page looked', function () {
    [, , $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'checking'])->save();

    expect(Imports::readAgain($import, ['api_key' => 'x']))->toBeNull()
        ->and($import->fresh()->status)->toBe(Import::READY);
});

/** Hands over until the ports count as handed over: every app has its domains, and each answered. */
function handoffHanded(Workspace $workspace, Import $import): void
{
    handoffVerifying($workspace, $import);
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    expect($import->fresh()->handoff_state)->toBe('handed');
}

test('once handed over, a rollback or deploy that takes a moved app’s domains, or its port, off ServerOS’s proxy is refused', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    // A Compose app from git (Dokploy's sourceType git), which the panel offers versions of.
    $edgeJob = DaemonJob::query()->where('service', 'edge')->sole();
    $edgeJob->forceFill(['command' => ['job' => [...$edgeJob->command['job'], 'repo' => 'https://github.com/acme/edge.git']]])->save();
    handoffHanded($workspace, $import);
    $handed = fn (string $app) => DaemonJob::query()->findOrFail(ImportItem::query()->where('service', $app)->sole()->handoff_job_id)->command['job'];
    $edge = $handed('edge');
    $queue = app(DaemonJobQueue::class);
    $sent = count(dokployHandoffJobsSent());

    // The release before the handoff has neither its domains nor the port the proxy reaches it on, and Traefik is stopped.
    $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/apps/edge/rollback", ['commit' => str_repeat('b', 40), 'confirm' => 'edge'])
        ->assertStatus(409)
        ->assertJson(['error' => 'edge has its domains on ServerOS’s proxy, which has ports 80 and 443 while Dokploy’s Traefik is stopped, and this would take edge.example.com off it. Hand the ports back on the import first.']);
    // Nor a deploy that leaves out a domain, of a Compose app or any other.
    expect(fn () => $queue->deploy($machine, $workspace->owner, [...$handed('storefront'), 'domains' => ['other.example.com']]))
        ->toThrow(RuntimeException::class, 'storefront has its domains on ServerOS’s proxy, which has ports 80 and 443 while Dokploy’s Traefik is stopped, and this would take shop.example.com off it. Hand the ports back on the import first.');
    // Nor one of a Compose app that no longer publishes the port the proxy reaches it on.
    $compose = Yaml::parse($edge['files']['compose.yaml']);
    unset($compose['services']['web']['ports']);
    expect(fn () => $queue->deploy($machine, $workspace->owner, [...$edge, 'files' => ['compose.yaml' => Yaml::dump($compose, 8, 2)]]))
        ->toThrow(RuntimeException::class, 'ServerOS’s proxy reaches edge on 127.0.0.1:20000 since the ports were handed over, and this would take that away. Hand the ports back on the import first.')
        ->and(fn () => $queue->deploy($machine, $workspace->owner, [...$edge, 'port' => 20001]))
        ->toThrow(RuntimeException::class, 'ServerOS’s proxy reaches edge on 127.0.0.1:20000 since the ports were handed over, and this would take that away. Hand the ports back on the import first.')
        ->and(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and($import->fresh()->handoff_state)->toBe('handed');

    // Deployed again as the handoff left it, or with a domain more, it goes.
    $queue->deploy($machine, $workspace->owner, $edge);
    $queue->deploy($machine, $workspace->owner, [...$handed('storefront'), 'domains' => ['shop.example.com', 'www.example.com']]);
    expect(count(dokployHandoffJobsSent()))->toBe($sent + 2);
});

test('the apps get their domains one at a time, with the machine’s proxy installed already too, as it takes one change at a time', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'], ['key' => 'systemd:caddy.service', 'name' => 'caddy', 'status' => 'inactive']]]])->save();
    $sent = count(dokployHandoffJobsSent()) + 2;
    handoffStopped($workspace, $import);
    $deployed = fn () => collect(dokployHandoffJobsSent())->slice($sent)->where('type', 'deploy')->pluck('service')->reject(fn (string $s) => str_starts_with($s, 'dokploy-handoff-'))->values()->all();
    $onItsWay = fn () => ImportItem::query()->whereIn('handoff_state', ['sending', 'guarding', 'locking', 'routing'])->pluck('service')->all();
    $finish = fn (string $app) => finishHandoffJob(ImportItem::query()->where('service', $app)->sole()->handoff_job_id, 'succeeded');

    expect($deployed())->toBe(['storefront'])
        ->and($onItsWay())->toBe(['storefront']);
    $finish('storefront');
    expect($deployed())->toBe(['storefront', 'edge'])
        ->and($onItsWay())->toBe(['edge']);
    $finish('edge');
    // The one behind basic auth: its placeholder, its login, then its domains, with nothing else on its way meanwhile.
    expect($deployed())->toBe(['storefront', 'edge', 'admin'])
        ->and($onItsWay())->toBe(['admin']);
    $finish('admin');
    expect($onItsWay())->toBe(['admin']);
    $finish('admin');
    expect($deployed())->toBe(['storefront', 'edge', 'admin', 'admin'])
        ->and($onItsWay())->toBe(['admin']);
    $finish('admin');
    expect($import->fresh()->handoff_state)->toBe('verifying');
});

test('an app that doesn’t take its domains stops the ones after it from being sent, and it all goes back', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'], ['key' => 'systemd:caddy.service', 'name' => 'caddy', 'status' => 'inactive']]]])->save();
    $sent = count(dokployHandoffJobsSent()) + 2;
    handoffStopped($workspace, $import);

    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'failed');
    expect(collect(dokployHandoffJobsSent())->slice($sent)->where('type', 'deploy')->pluck('service')->reject(fn (string $s) => str_starts_with($s, 'dokploy-handoff-'))->values()->all())->toBe(['storefront'])
        ->and(ImportItem::query()->whereIn('service', ['edge', 'admin'])->pluck('handoff_note')->unique()->values()->all())->toBe(['Not tried: an app before it didn’t take its domains.'])
        ->and($import->fresh()->handoff_state)->toBe('restoring');
});

/** Load balancing's routes for another machine's app on this one as its edge proxy: a list of upstreams, not a deploy. */
function handoffEdgeRoute(Machine $machine, array $domains, int $ago): DaemonJob
{
    return DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $machine->workspace->owner_id,
        'kind' => 'upstreams', 'service' => 'blog', 'trigger' => 'scale-node', 'state' => 'succeeded', 'created_at' => now()->subSeconds($ago), 'finished_at' => now(),
        'command' => ['job' => ['type' => 'upstreams', 'service' => 'blog', 'edge' => true, 'domains' => $domains, 'remote' => ['10.8.0.2:20001']]]]);
}

test('handing back is refused while another machine’s app has domains on this machine’s proxy as its edge proxy', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $import->forceFill(['handoff_state' => 'handed', 'handed_at' => now(), 'handoff_facts' => ['restart' => 'always', 'dashboard' => []]])->save();
    handoffEdgeRoute($machine, ['Blog.Example.com'], 60);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: blog.example.com. Handing back would take them offline, since only one of the two can have ports 80 and 443. Take those domains off their apps first, then hand back.']);
    expect($import->fresh()->handoff_state)->toBe('handed')
        ->and(dokployHandoffJobsSent())->toBe([]);

    // Its route taken off the machine since: it hands back.
    handoffEdgeRoute($machine, [], 30);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(handoffRestoresSent())->toBe(1);
});

test('a handoff that goes back by itself leaves the ports with ServerOS’s proxy while it’s another machine’s app’s edge proxy', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff")->assertSessionHasNoErrors();
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded', ['exit_code' => 0], [traefikAnswer(dokployRouters())]);
    handoffEdgeRoute($machine, ['blog.example.com'], 60);
    finishHandoffJob($import->fresh()->handoff_job_id, 'failed');

    // Traefik isn't started, so the edge route stays online, and Hand back stays open.
    expect(handoffRestoresSent())->toBe(0)
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: blog.example.com. It wasn’t given the ports back');
});

test('a handoff’s one-off step isn’t recorded as a deploy that finished or failed, but a moved app’s deploy is', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $steps = DaemonJob::query()->where('trigger', DokployHandoff::STEP_TRIGGER)->get();
    $app = DaemonJob::query()->findOrFail(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id);
    $app->forceFill(['state' => 'failed', 'finished_at' => now()])->save();

    // The stop, as it finished, and as it would have had it found routes it didn't expect.
    JobOutcomes::record($steps->sole()->fresh());
    $steps->sole()->forceFill(['state' => 'failed'])->save();
    JobOutcomes::record($steps->sole()->fresh());
    JobOutcomes::record($app->fresh());
    expect($steps)->toHaveCount(1)
        ->and(Activity::query()->whereIn('action', ['service.deploy_done', 'service.deploy_failed'])->pluck('subject')->all())->toBe(['storefront']);
});

/**
 * One of the import's own apps deployed again with these domains, a second later: what it has on ServerOS's proxy now.
 *
 * @param  list<string>  $domains
 */
function handoffOwnAppDomains(Machine $machine, string $app, array $domains): DaemonJob
{
    test()->travel(1)->seconds();
    $latest = Placement::latestDeploy($machine, $app);

    return DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $machine->workspace->owner_id, 'kind' => 'deploy', 'service' => $app,
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => [...$latest->command['job'], 'domains' => $domains]]]);
}

test('a domain one of the import’s own apps was given since the handoff keeps the ports with ServerOS’s proxy: Hand back refuses, and the watchdog leaves them there', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffHanded($workspace, $import);
    // The moved storefront gets www.shop.example.com as well, on ServerOS's proxy: Traefik has no route for it.
    $www = handoffOwnAppDomains($machine, 'storefront', ['shop.example.com', 'www.shop.example.com']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])
        ->assertSessionHasErrors(['import' => 'Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: www.shop.example.com. Handing back would take them offline, since only one of the two can have ports 80 and 443. Take those domains off their apps first, then hand back.']);
    expect($import->fresh()->handoff_state)->toBe('handed')
        ->and(handoffRestoresSent())->toBe(0);

    // The watchdog's own tries leave the ports with the proxy too, and say why.
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'updated_at' => now()->subHour()]);
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(handoffRestoresSent())->toBe(0)
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toContain('Apps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: www.shop.example.com. It wasn’t given the ports back')
        ->and($import->fresh()->handoff_facts['settled'] ?? null)->toBeTrue();

    // Taken off again, it hands back.
    $www->forceFill(['command' => ['job' => [...$www->command['job'], 'domains' => ['shop.example.com']]]])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect(handoffRestoresSent())->toBe(1);
});

test('a handoff that stalls goes back by itself only while none of the import’s own apps has a domain the handoff didn’t give it', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    // The edge app, still waiting its turn, was given a domain of its own meanwhile.
    handoffOwnAppDomains($machine, 'edge', ['www.shop.example.com']);
    DaemonJob::query()->whereKey(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id)
        ->update(['state' => 'running', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    Import::query()->whereKey($import->id)->update(['updated_at' => now()->subMinutes(10)]);
    $machine->forceFill(['last_seen_at' => now()])->save();

    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect(handoffRestoresSent())->toBe(0)
        ->and($import->fresh())->handoff_state->toBe('failed')->handed_at->not->toBeNull()
        ->and($import->fresh()->handoff_note)->toBe("It stalled partway.\nApps on old-box have domains on ServerOS’s proxy now that Dokploy’s Traefik has no route for: www.shop.example.com. It wasn’t given the ports back, to keep them online. Take those domains off their apps, or give them to Dokploy, then hand back.")
        ->and(Activity::query()->where('action', 'import.handoff_stalled')->exists())->toBeFalse();
});

test('a hand back takes only the domains the handoff gave each app off it: one it was given since stays', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffJoined($import, $machine);
    handoffHanded($workspace, $import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    // Given while the hand back runs, by deploys that keep the handoff's domains.
    handoffOwnAppDomains($machine, 'storefront', ['shop.example.com', 'www.shop.example.com']);
    handoffOwnAppDomains($machine, 'admin', ['admin.example.com', 'login.example.com']);

    $sent = count(dokployHandoffJobsSent());
    finishHandoffJob($import->fresh()->handoff_job_id, 'succeeded');
    $back = collect(dokployHandoffJobsSent())->slice($sent)->keyBy('service');
    expect($import->fresh()->handoff_state)->toBe('restored')
        ->and($back['storefront'])->toMatchArray(['network' => 'dokploy-network', 'domains' => ['www.shop.example.com'], 'https' => true])
        ->and($back['admin'])->toMatchArray(['domains' => ['login.example.com']])
        ->and($back['edge']['domains'])->toBe([]);
});

test('a handoff whose first app takes more than five minutes, installing the proxy, isn’t handed back as its word comes, nor while the next app is sent', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $first = ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id;

    // Six minutes on, it's still running, and says so.
    $this->travel(6)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    DaemonJob::query()->whereKey($first)->update(['state' => 'running', 'updated_at' => now()->subSeconds(20)]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('routing');

    // It has finished, and its word is on its way to the handoff.
    DaemonJob::query()->whereKey($first)->update(['state' => 'succeeded', 'finished_at' => now(), 'updated_at' => now()]);
    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    expect($import->fresh()->handoff_state)->toBe('routing')
        ->and(handoffRestoresSent())->toBe(0);

    // Its word comes, and the watchdog looks again while the next app is being sent, with no job of its own yet.
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) {
        if ((json_decode($request->body(), true)['command']['job']['service'] ?? null) === 'edge') {
            test()->artisan('imports:watch-handoffs')->assertSuccessful();
        }

        return Http::response(['queued' => true], 202);
    }]);
    app(DokployHandoff::class)->jobFinished(DaemonJob::query()->findOrFail($first));
    expect($import->fresh()->handoff_state)->toBe('routing')
        ->and(handoffRestoresSent())->toBe(0)
        ->and(ImportItem::query()->pluck('handoff_state', 'service')->all())->toBe(['storefront' => 'routed', 'edge' => 'routing', 'admin' => 'waiting']);
});

test('once a hand back has taken the handoff over, no app’s job goes out after it, though what sends it read the handoff before', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $handoff = app(DokployHandoff::class);

    // The storefront took its domains, and the next app is about to go, as the handoff read it, when a hand back takes over.
    $read = $import->fresh();
    ImportItem::query()->where('service', 'storefront')->update(['handoff_state' => 'routed']);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(handoffRestoresSent())->toBe(1);
    $sent = count(dokployHandoffJobsSent());
    (fn () => $this->release($read, $workspace->owner))->call($handoff);
    expect(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and(ImportItem::query()->where('service', 'edge')->sole()->handoff_state)->toBe('waiting');
});

test('once a hand back has taken the handoff over, an app behind basic auth doesn’t get its domains after it, though what sends them read the handoff before', function () {
    [$workspace, , $import] = dokployHandoffImport();
    handoffStopped($workspace, $import);
    $handoff = app(DokployHandoff::class);
    // Its login is in, and its domains would follow.
    finishHandoffJob(ImportItem::query()->where('service', 'storefront')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'edge')->sole()->handoff_job_id, 'succeeded');
    finishHandoffJob(ImportItem::query()->where('service', 'admin')->sole()->handoff_job_id, 'succeeded');
    $admin = ImportItem::query()->where('service', 'admin')->sole();
    expect($admin->handoff_state)->toBe('locking');
    $admin->setRelation('import', $import->fresh());
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $sent = count(dokployHandoffJobsSent());
    $login = DaemonJob::query()->findOrFail($admin->handoff_job_id);
    $login->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    (fn () => $this->itemFinished($admin, $login))->call($handoff);
    expect(count(dokployHandoffJobsSent()))->toBe($sent)
        ->and($admin->fresh()->handoff_state)->toBe('locking');
});

test('a restore the machine never says a word of is sent again within minutes, not once a deploy’s half an hour is up', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    handoffHanded($workspace, $import);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/handoff", ['back' => true])->assertSessionHasNoErrors();
    $restore = DaemonJob::query()->findOrFail($import->fresh()->handoff_job_id);
    expect(handoffRestoresSent())->toBe(1);
    $look = function () use ($machine) {
        $machine->forceFill(['last_seen_at' => now()])->save();
        test()->artisan('imports:watch-handoffs')->assertSuccessful();
    };

    // Five minutes on, it may still be pulling the image.
    $this->travel(5)->minutes();
    $look();
    expect($import->fresh()->handoff_job_id)->toBe($restore->id);

    // Six minutes on, it would be lost, but for a step sent before it, still within its time, which it waits for.
    $this->travel(1)->minutes();
    $before = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
        'service' => "dokploy-handoff-{$import->id}", 'state' => 'running', 'command' => ['job' => ['type' => 'deploy', 'health' => ['start_period_secs' => 240]]]]);
    DaemonJob::query()->whereKey($before->id)->update(['created_at' => $restore->created_at->subMinute(), 'updated_at' => now()->subMinute()]);
    $look();
    expect($import->fresh()->handoff_job_id)->toBe($restore->id);

    // Once that one's done, the restore's silence counts: it goes again.
    $before->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $look();
    expect($import->fresh())->handoff_state->toBe('restoring')
        ->handoff_job_id->not->toBe($restore->id)
        ->and(handoffRestoresSent())->toBe(2);
});

test('the panel hands back by itself as the workspace’s owner once whoever made the import has left, or may no longer hand the ports over', function () {
    [$workspace, $machine, $import] = dokployHandoffImport();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $import->forceFill(['user_id' => $admin->id])->save();
    $failed = function () use ($import, $machine) {
        Import::query()->whereKey($import->id)->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handed_at' => now()->subHour(),
            'handoff_note' => 'Couldn’t give the ports back to Dokploy’s Traefik: gave up after 150s',
            'handoff_facts' => json_encode(['restart' => 'always', 'dashboard' => []]), 'updated_at' => now()->subHour()]);
        $machine->forceFill(['last_seen_at' => now()])->save();
        test()->artisan('imports:watch-handoffs')->assertSuccessful();

        return DaemonJob::query()->findOrFail($import->fresh()->handoff_job_id)->user_id;
    };

    // Still an admin there: as them.
    expect($failed())->toBe($admin->id);

    // Made a member, who can't hand the ports over: as the owner.
    $workspace->members()->updateExistingPivot($admin->id, ['role' => 'member']);
    expect($failed())->toBe($workspace->owner_id);

    // Gone from the workspace, or deleted: as the owner too, and when the machine comes back.
    $workspace->members()->detach($admin->id);
    expect($failed())->toBe($workspace->owner_id);
    $admin->delete();
    Import::query()->whereKey($import->id)->update(['handoff_state' => 'awaiting', 'handoff_job_id' => null]);
    app(DokployHandoff::class)->machineBack($machine->fresh());
    expect($import->fresh()->handoff_state)->toBe('restoring')
        ->and(DaemonJob::query()->findOrFail($import->fresh()->handoff_job_id)->user_id)->toBe($workspace->owner_id);
});

test('the watchdog looks for steps’ containers left behind only on machines where a handoff has the ports, is partway, or ended lately', function () {
    $left = function (string $state, ?CarbonInterface $handed, CarbonInterface $changed, ?string $rejoining = null): Machine {
        [$workspace, $machine, $import] = dokployHandoffImport();
        $service = "dokploy-handoff-{$import->id}";
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'trigger' => DokployHandoff::STEP_TRIGGER,
            'service' => $service, 'state' => 'succeeded', 'finished_at' => now()->subDays(3), 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
        $machine->forceFill(['inventory' => ['services' => [...$machine->inventory['services'],
            ['key' => "docker:h{$import->id}", 'name' => "serveros-{$service}-handoff-1", 'status' => 'exited', 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$service}"]]]]])->save();
        if ($rejoining !== null) {
            ImportItem::query()->where('import_id', $import->id)->where('service', $rejoining)->update(['handoff_state' => 'rejoining']);
        }
        Import::query()->whereKey($import->id)->update(['handoff_state' => $state, 'handed_at' => $handed, 'updated_at' => $changed]);

        return $machine;
    };
    $handed = $left('handed', now()->subDays(3), now()->subDays(3));
    $restoredNow = $left('restored', null, now()->subHour());
    $rejoining = $left('restored', null, now()->subDays(3), 'storefront');
    $restoredLongAgo = $left('restored', null, now()->subDays(3));
    $failedLongAgo = $left('failed', null, now()->subDays(3));

    $this->artisan('imports:watch-handoffs')->assertSuccessful();
    $removed = DaemonJob::query()->where('kind', 'service_remove')->pluck('machine_id')->sort()->values()->all();
    expect($removed)->toBe([$handed->id, $restoredNow->id, $rejoining->id])
        ->and($removed)->not->toContain($restoredLongAgo->id)->not->toContain($failedLongAgo->id);
});

test('an import whose ports are handed over, or being handed over, isn’t discarded, and says to hand them back rather than switch its domains back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    $handBack = 'Its ports 80 and 443 are handed over to ServerOS’s proxy, or being handed over. Hand them back before discarding it.';

    foreach ([['handoff_state' => 'handed', 'handed_at' => now()], ['handoff_state' => 'routing', 'handed_at' => now()], ['handoff_state' => 'checking', 'handed_at' => null], ['handoff_state' => 'failed', 'handed_at' => now()]] as $state) {
        $import->forceFill($state)->save();
        $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertSessionHasErrors(['import' => $handBack]);
    }

    // Handed back, with its domains still switched: that's what it says then.
    $import->forceFill(['handoff_state' => 'restored', 'handed_at' => null])->save();
    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before discarding it.']);
    expect(Import::query()->whereKey($import->id)->exists())->toBeTrue();
});

test('an import whose ports are handed over isn’t read again, and says to hand them back first rather than switch its domains back', function () {
    [$workspace, , $import] = dokployHandoffImport();
    Queue::fake([ReadImport::class]);
    $import->forceFill(['switch_state' => 'switched', 'switched_at' => now(), 'handoff_state' => 'handed', 'handed_at' => now()])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => 'Its ports 80 and 443 are handed over to ServerOS’s proxy. Hand them back before reading it again.']);
    expect(mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_good'])['text'])
        ->toContain('Its ports 80 and 443 are handed over to ServerOS’s proxy. Hand them back (hand_over_import_ports with back) before reading it again.');

    // Switched only, it's the domains that go back first.
    $import->forceFill(['handoff_state' => 'restored', 'handed_at' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => 'Its domains are switched to ServerOS. Switch them back before reading it again.']);
    Queue::assertNotPushed(ReadImport::class);
});
