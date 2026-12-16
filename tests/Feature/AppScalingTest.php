<?php

use App\Enums\Feature;
use App\Enums\Limit;
use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppPage;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use App\Support\Deploys\ScalingReason;
use App\Support\Deploys\ServiceLabels;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Health\ServiceWatcher;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

const SCALED_COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** @return array{0: Workspace, 1: Machine, 2: string, 3: DaemonJob} */
function scaledApp(string $version = '0.1.1-pre.54', array $job = []): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.scaling_since', '0.1.1-pre.54');
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => $version, 'proxy' => 'caddy',
        'facts' => ['cpu_cores' => 4, 'memory_bytes' => 8 * 1024 ** 3], 'memory_used_mb' => 2048,
    ])->save();

    $live = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'succeeded', 'log' => [], 'result' => ['replicas' => 1], 'finished_at' => now()->subHour(),
        'command' => ['job' => [
            'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => SCALED_COMMIT, 'port' => 3000, 'env' => [],
            'domains' => ['shop.example.com'], 'health' => ['path' => '/up', 'expected_status' => 200], ...$job,
        ]],
    ]);
    $live->forceFill(['created_at' => now()->subHour()])->save();

    return [$workspace, $machine, $workspace->url().'/machines/'.$machine->id.'/apps/shop/scaling', $live];
}

/** @return list<array<string, mixed>> */
function sentScaleJobs(string $type = 'scale'): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (HttpRequest $request) => json_decode($request->body(), true)['command']['job'])
        ->filter(fn (array $job) => $job['type'] === $type)
        ->values()
        ->all();
}

/** The app's live container and `$copies - 1` copies in the inventory, each with CPU readings. */
function runningCopies(Machine $machine, int $copies, ?float $cpu = null, int $seconds = 600, int $memUsed = 100 * 1024 * 1024): void
{
    $services = [];
    $stats = [];
    for ($n = 1; $n <= $copies; $n++) {
        $key = 'docker:'.str_pad((string) $n, 12, '0', STR_PAD_LEFT);
        $name = 'serveros-shop-'.substr(SCALED_COMMIT, 0, 12).($n > 1 ? "-c{$n}" : '');
        $services[] = ['key' => $key, 'name' => $name, 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'origin' => 'created', 'details' => ['managed' => 'true']];
        $stats[$key] = ['cpu' => $cpu, 'memUsed' => $memUsed, 'at' => now()->getTimestamp()];
        if ($cpu !== null) {
            $rows = [];
            for ($ago = 0; $ago <= $seconds; $ago += 15) {
                $rows[] = ['machine_id' => $machine->id, 'service' => $key, 'ts' => now()->getTimestamp() - $ago, 'cpu' => $cpu, 'mem_used' => $memUsed];
            }
            ServiceSample::query()->insert($rows);
        }
    }
    $machine->forceFill([
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => $services],
        'service_stats' => $stats,
    ])->save();
}

function setReplicas(Machine $machine, int $replicas): void
{
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'succeeded',
        'log' => [], 'result' => ['replicas' => $replicas], 'finished_at' => now()->subMinutes(30),
        'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => $replicas]],
    ])->forceFill(['created_at' => now()->subMinutes(30)])->save();
}

function autoscaleOn(Machine $machine, User $user, int $min = 1, int $max = 6, int $target = 60): void
{
    $settings = $machine->app_settings ?? [];
    $settings['shop'] = [...($settings['shop'] ?? []), 'scaling' => ['mode' => 'auto', 'min' => $min, 'max' => $max, 'cpu_target' => $target, 'user_id' => $user->id]];
    $machine->forceFill(['app_settings' => $settings])->save();
}

test('a number of copies set by hand is sent to the machine straight away and logged', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1);

    $response = $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3])->assertOk();
    $jobId = $response->json('jobId');

    expect(sentScaleJobs())->toBe([['type' => 'scale', 'service' => 'shop', 'replicas' => 3, 'drain_secs' => AppScaling::DRAIN_SECS]])
        ->and(DaemonJob::query()->find($jobId)->kind)->toBe('scale')
        ->and(AppScaling::setting($machine->fresh(), 'shop'))->toMatchArray(['mode' => 'manual', 'replicas' => 3]);
    $event = AppScalingEvent::query()->sole();
    expect($event->only(['action', 'from_replicas', 'to_replicas', 'reason', 'daemon_job_id', 'user_id']))->toBe([
        'action' => 'manual', 'from_replicas' => 1, 'to_replicas' => 3, 'reason' => 'Set to 3 copies.', 'daemon_job_id' => $jobId, 'user_id' => $workspace->owner_id,
    ]);
    expect($response->json('events.0.reason'))->toBe('Set to 3 copies.')
        ->and($response->json('pending.replicas'))->toBe(3);
    expect(ActivityLine::describe(Activity::query()->where('action', 'app.scaling')->sole(), false))
        ->verb->toBe('scaled')->after->toBe('to 3 copies');

    // A second change waits for the first to finish.
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'shop is already being scaled. Try again once that’s finished.']);

    // Done: the machine runs 3. Turning scaling off goes back to one copy.
    DaemonJob::query()->whereKey($jobId)->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 3]), 'finished_at' => now()]);
    expect(AppScaling::running($machine, 'shop'))->toBe(3);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'off'])->assertOk();
    expect(sentScaleJobs()[1]['replicas'])->toBe(1)
        ->and($machine->fresh()->app_settings['shop'] ?? [])->not->toHaveKey('scaling')
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Scaling was turned off, so the app runs as one copy again.');
});

test('deploys keep a scaled app’s copies, and say nothing for one that isn’t scaled', function () {
    [$workspace, $machine] = scaledApp();
    $deploy = fn () => app(DaemonJobQueue::class)->deploy($machine->fresh(), $workspace->owner, ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('b', 40), 'domains' => ['shop.example.com'], 'health' => ['path' => '/up'], 'replicas' => 9]);

    $deploy();
    expect(sentScaleJobs('deploy')[0])->not->toHaveKey('replicas');

    $settings = $machine->app_settings ?? [];
    $settings['shop'] = ['scaling' => ['mode' => 'manual', 'replicas' => 3]];
    $machine->forceFill(['app_settings' => $settings])->save();
    $deploy();
    expect(sentScaleJobs('deploy')[1]['replicas'])->toBe(3);

    // Auto: none, so the daemon keeps as many as run when the deploy starts.
    autoscaleOn($machine, $workspace->owner, 2, 5);
    setReplicas($machine, 4);
    DaemonJob::query()->where('kind', 'deploy')->where('state', 'queued')->update(['state' => 'failed']);
    $deploy();
    expect(sentScaleJobs('deploy')[2])->not->toHaveKey('replicas');

    // Turned off, or no longer safe to copy, while copies still run: they go.
    $settings = $machine->fresh()->app_settings;
    unset($settings['shop']['scaling']);
    $machine->forceFill(['app_settings' => $settings])->save();
    DaemonJob::query()->where('kind', 'deploy')->where('state', 'queued')->update(['state' => 'failed']);
    $deploy();
    expect(sentScaleJobs('deploy')[3]['replicas'])->toBe(1);

    // An older daemon is sent none.
    $machine->forceFill(['daemon_version' => '0.1.1-pre.53'])->save();
    DaemonJob::query()->where('kind', 'deploy')->where('state', 'queued')->update(['state' => 'failed']);
    $deploy();
    expect(sentScaleJobs('deploy')[4])->not->toHaveKey('replicas');
});

test('apps that aren’t safe to copy are refused, and so is an older daemon', function (array $job, ?string $version, string $message) {
    [$workspace, , $url] = scaledApp($version ?? '0.1.1-pre.54', $job);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => $message]);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'auto', 'min' => 1, 'max' => 3, 'cpu_target' => 70])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => $message]);
    expect(sentScaleJobs())->toBe([]);
})->with([
    'volumes' => [['volumes' => [['name' => 'uploads', 'path' => '/app/uploads']]], null, 'This app keeps data in volumes, and copies would share it. Keep the data in a database or object storage instead.'],
    'no health check' => [['health' => null], null, 'This app has no health check, so a new copy can’t be told to be up before it gets requests. Add one in its deploy settings.'],
    'no domain' => [['domains' => []], null, 'Copies share requests through ServerOS’s reverse proxy, so the app needs a domain it serves.'],
    'compose' => [['compose_file' => 'compose.yaml'], null, 'This app runs from a Compose file. Set replicas there instead.'],
    'database' => [['repo' => '', 'build' => ['method' => 'image', 'image' => 'postgres:17']], null, 'This app is a database. Copies of it would each keep their own data, so it runs as one.'],
    'old daemon' => [[], '0.1.1-pre.53', 'web-1’s daemon is too old to run an app as several copies. It updates itself, or run “sudo serverosd update” on the server.'],
]);

test('an app with scheduled commands is refused', function () {
    [$workspace, $machine, $url] = scaledApp();
    $machine->forceFill(['app_settings' => ['shop' => ['schedules' => [['id' => 'abc123', 'command' => 'php artisan schedule:run', 'cron' => '* * * * *']]]]])->save();

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'This app runs scheduled commands, which have to run once. Move them to an app of their own first.']);
});

test('copies aren’t started during a deploy, beyond the machine’s memory, or by people who can’t manage machines', function () {
    [$workspace, $machine, $url, $live] = scaledApp();
    runningCopies($machine, 1, memUsed: 1024 * 1024 * 1024);

    // 8 GB, 2 GB used, 819 MB kept free: 4 copies of 1280 MB fit.
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 6])->assertUnprocessable()
        ->assertJsonValidationErrors(['replicas' => 'web-1 has memory for 4 more copies, at about 1280 MB each.']);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 21])->assertUnprocessable()->assertJsonValidationErrors('replicas');
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'auto', 'min' => 3, 'max' => 2, 'cpu_target' => 70])->assertUnprocessable()->assertJsonValidationErrors('max');

    $live->replicate()->fill(['id' => (string) Str::uuid(), 'state' => 'running', 'finished_at' => null])->save();
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'shop is deploying. Change its copies once that’s finished.']);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertForbidden();
    $this->actingAs($viewer)->getJson($url)->assertOk()->assertJsonPath('running', 1);
    expect(sentScaleJobs())->toBe([]);
});

test('the autoscaler scales up fast when CPU is over the target, and waits a minute before the next', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 2);
    // Each copy uses 30% of the machine's 4 CPUs: 120% of the one CPU it's counted against.
    runningCopies($machine, 2, cpu: 30.0);

    $this->artisan('apps:autoscale')->expectsOutputToContain('Scaled 1 app(s) up')->assertSuccessful();
    expect(sentScaleJobs())->toHaveCount(1)
        ->and(sentScaleJobs()[0]['replicas'])->toBe(4);
    $event = AppScalingEvent::query()->sole();
    expect($event->only(['action', 'from_replicas', 'to_replicas']))->toBe(['action' => 'up', 'from_replicas' => 2, 'to_replicas' => 4])
        ->and($event->reason)->toBe('CPU averaged 120% a copy over 2 minutes, over the 60% target.')
        ->and($event->metrics)->toMatchArray(['cpu' => 120, 'target' => 60, 'copies' => 2])
        ->and(DaemonJob::query()->find($event->daemon_job_id)->trigger)->toBe(AppScaling::TRIGGER);

    // While it runs, nothing more is asked.
    $this->artisan('apps:autoscale')->assertSuccessful();
    expect(sentScaleJobs())->toHaveCount(1)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Holding steady: the last change is still being made.');

    // Done, still busy: under a minute since, it waits.
    DaemonJob::query()->whereKey($event->daemon_job_id)->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 4]), 'finished_at' => now()]);
    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 4, cpu: 30.0);
    $this->artisan('apps:autoscale')->assertSuccessful();
    expect(sentScaleJobs())->toHaveCount(1)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('CPU is 120% a copy, over the 60% target, but the last change was under a minute ago.');

    // A minute on, it goes up again, to the maximum.
    $this->travel(61)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 4, cpu: 30.0);
    $this->artisan('apps:autoscale')->assertSuccessful();
    expect(sentScaleJobs()[1]['replicas'])->toBe(6);
});

test('the autoscaler scales down one copy at a time, and only after ten quiet minutes since the last change', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 4);
    runningCopies($machine, 4, cpu: 2.5); // 10% of a CPU each
    AppScaling::record($machine, 'shop', 'up', 2, 4, 'earlier');

    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toBe([])
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('CPU peaked at 10% a copy, so one fewer would do, but the last change was under 10 minutes ago.');

    // Five minutes on, still not: the ten minutes it looks at must all be at 4 copies.
    $this->travel(301)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 4, cpu: 2.5);
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toBe([]);

    $this->travel(300)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 4, cpu: 2.5);
    app(Autoscaler::class)->run();
    expect(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('CPU peaked at 10% a copy over 10 minutes: one fewer stays under the 60% target.')
        ->and(sentScaleJobs())->toHaveCount(1)
        ->and(sentScaleJobs()[0]['replicas'])->toBe(3)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('CPU peaked at 10% a copy over 10 minutes: one fewer stays under the 60% target.');
});

test('one busy minute in the last ten keeps every copy', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 3);
    runningCopies($machine, 3, cpu: 2.5);
    // Eight minutes ago, for two minutes, every copy was at 50% of its CPU: 75% each with one fewer.
    $now = now()->getTimestamp();
    ServiceSample::query()->whereBetween('ts', [$now - 540, $now - 420])->delete();
    for ($n = 1; $n <= 3; $n++) {
        for ($ts = $now - 540; $ts <= $now - 420; $ts += 15) {
            ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => 'docker:'.str_pad((string) $n, 12, '0', STR_PAD_LEFT), 'ts' => $ts, 'cpu' => 12.5]);
        }
    }

    $decision = app(Autoscaler::class)->decide($machine->fresh(), 'shop');
    expect($decision['action'])->toBe('hold')
        ->and($decision['reason']->english())->toStartWith('CPU is ')
        ->and($decision['reason']->english())->toEndWith('near the 60% target.');
});

test('the autoscaler holds steady when usage is missing, while deploying, and when there’s no memory for another copy', function () {
    [$workspace, $machine, , $live] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 3);
    runningCopies($machine, 2, cpu: 30.0);

    $autoscaler = app(Autoscaler::class);
    expect($autoscaler->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: usage is missing for 1 of 3 copies.');

    // Every copy is there, one has said nothing for two minutes.
    runningCopies($machine, 3);
    ServiceSample::query()->where('service', 'docker:000000000003')->delete();
    ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => 'docker:000000000003', 'ts' => now()->getTimestamp() - 120, 'cpu' => 30.0]);
    ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => 'docker:000000000001', 'ts' => now()->getTimestamp(), 'cpu' => 30.0]);
    ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => 'docker:000000000002', 'ts' => now()->getTimestamp(), 'cpu' => 30.0]);
    expect($autoscaler->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: no recent usage from 1 of 3 copies.');

    // The same hold a minute later counts up the row instead of adding one.
    $autoscaler->run();
    $autoscaler->run();
    expect(AppScalingEvent::query()->count())->toBe(1)
        ->and(AppScalingEvent::query()->sole()->repeats)->toBe(2);

    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 3, cpu: 30.0);
    $live->replicate()->fill(['id' => (string) Str::uuid(), 'state' => 'running', 'finished_at' => null])->save();
    expect($autoscaler->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: the app is deploying.');
    DaemonJob::query()->where('state', 'running')->update(['state' => 'succeeded']);

    // 8 GB, 7.5 GB used: no room for a copy of 125 MB beside the reserve.
    $machine->forceFill(['memory_used_mb' => 7600])->save();
    $decision = $autoscaler->decide($machine->fresh(), 'shop');
    expect($decision['action'])->toBe('hold')
        ->and($decision['reason']->english())->toContain('hasn’t the memory for another copy (about 125 MB)');

    // Room for one: it goes up by one, not the three CPU asks for.
    $machine->forceFill(['memory_used_mb' => 7200])->save();
    $decision = $autoscaler->decide($machine->fresh(), 'shop');
    expect($decision)->toMatchArray(['action' => 'up', 'from' => 3, 'to' => 4])
        ->and($decision['reason']->english())->toEndWith('Only 1 more fit in web-1’s memory.');

    // A machine that isn't reporting is left alone.
    $machine->forceFill(['last_seen_at' => now()->subHour()])->save();
    expect($autoscaler->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: web-1 isn’t reporting.');
    expect(sentScaleJobs())->toBe([]);
});

test('the autoscaler keeps an app within its limits, and refuses one that became unsafe', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 3, target: 60);
    runningCopies($machine, 1, cpu: 1.0);

    app(Autoscaler::class)->run();
    expect(sentScaleJobs()[0]['replicas'])->toBe(2)
        ->and(AppScalingEvent::query()->sole()->reason)->toBe('Below the minimum of 2.');

    $settings = $machine->fresh()->app_settings;
    $settings['shop']['schedules'] = [['id' => 'abc123', 'command' => 'true', 'cron' => '* * * * *']];
    $machine->forceFill(['app_settings' => $settings])->save();
    DaemonJob::query()->where('kind', 'scale')->where('state', 'queued')->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 2]), 'finished_at' => now()]);
    app(Autoscaler::class)->run();
    expect(AppScalingEvent::query()->latest('id')->first()->only(['action', 'reason']))->toBe([
        'action' => 'refused', 'reason' => 'This app runs scheduled commands, which have to run once. Move them to an app of their own first.',
    ]);

    // Whoever turned it on lost the right to manage machines.
    $settings['shop']['schedules'] = [];
    $settings['shop']['scaling']['min'] = 3;
    $other = User::factory()->create();
    $workspace->members()->attach($other, ['role' => 'viewer']);
    $settings['shop']['scaling']['user_id'] = $other->id;
    $machine->forceFill(['app_settings' => $settings])->save();
    app(Autoscaler::class)->run();
    expect(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Whoever turned on auto-scaling can no longer manage machines. Turn it on again as someone who can.')
        ->and(sentScaleJobs())->toHaveCount(1);
});

test('turning on auto-scaling is logged, and the Scaling tab shows the log with CPU a copy', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1, cpu: 10.0);

    $response = $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'auto', 'min' => 1, 'max' => 5, 'cpu_target' => 65])->assertOk();
    expect($response->json('jobId'))->toBeNull()
        ->and($response->json('setting'))->toMatchArray(['mode' => 'auto', 'min' => 1, 'max' => 5, 'cpuTarget' => 65, 'userId' => null])
        ->and($response->json('events.0.reason'))->toBe('Auto-scaling is on: 1 to 5 copies, aiming for 65% CPU a copy.')
        ->and($response->json('cpu'))->toEqual(40)
        ->and(AppScaling::setting($machine->fresh(), 'shop')['userId'])->toBe($workspace->owner_id);
});

test('a scaled app’s copies are listed as the app, not as services of their own', function () {
    expect(AppReleases::parse('serveros-shop-aaaaaaaaaaaa-c3'))->toBe(['app' => 'shop', 'commit' => 'aaaaaaaaaaaa', 'copy' => 3])
        ->and(AppReleases::parse('serveros-shop-aaaaaaaaaaaa-b-c2'))->toBe(['app' => 'shop', 'commit' => 'aaaaaaaaaaaa', 'copy' => 2])
        ->and(AppReleases::parse('serveros-shop-aaaaaaaaaaaa'))->toBe(['app' => 'shop', 'commit' => 'aaaaaaaaaaaa', 'copy' => 1]);

    [, $machine] = scaledApp();
    runningCopies($machine, 3);
    $visible = AppReleases::visible($machine->fresh());
    expect(array_column($visible, 'name'))->toBe(['serveros-shop-aaaaaaaaaaaa'])
        ->and(AppReleases::find($machine->fresh(), 'shop')['name'])->toBe('serveros-shop-aaaaaaaaaaaa')
        ->and(AppScaling::containers($machine->fresh(), 'shop'))->toHaveCount(3);
});

test('a scale up that took a while isn’t followed by another for the same spike', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 8, target: 60);
    runningCopies($machine, 4);
    // Asked for two minutes ago, done now: the copies' health checks were slow.
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'succeeded',
        'log' => [], 'result' => ['replicas' => 4], 'finished_at' => now(), 'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 4]],
    ]);
    AppScaling::record($machine, 'shop', 'up', 2, 4, 'spike', job: $job)->forceFill(['created_at' => now()->subMinutes(2)])->save();
    // Before it was done, 2 copies at 120%; since, 4 at 30%.
    $now = now()->getTimestamp();
    for ($ts = $now - 120; $ts < $now; $ts += 15) {
        foreach (['000000000001', '000000000002'] as $id) {
            ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => "docker:{$id}", 'ts' => $ts, 'cpu' => 30.0]);
        }
    }
    $this->travel(61)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();
    for ($ts = $now; $ts <= $now + 61; $ts += 15) {
        foreach (['000000000001', '000000000002', '000000000003', '000000000004'] as $id) {
            ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => "docker:{$id}", 'ts' => $ts, 'cpu' => 7.5]);
        }
    }

    $decision = app(Autoscaler::class)->decide($machine->fresh(), 'shop');
    expect($decision['action'])->toBe('hold')
        ->and($decision['metrics']['cpu'])->toEqual(30);
});

test('after the machine says it hasn’t the memory, the autoscaler waits before asking again', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 2);
    runningCopies($machine, 2, cpu: 30.0);
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'failed',
        'log' => [], 'error' => ['phase' => 'memory', 'message' => 'none fit'], 'finished_at' => now()->subMinutes(2),
        'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 4]],
    ]);
    AppScaling::record($machine, 'shop', 'up', 2, 4, 'spike', job: $job);

    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: web-1 said it hasn’t the memory for another copy.');
    $this->travel(9)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    ServiceSample::query()->delete();
    runningCopies($machine->fresh(), 2, cpu: 30.0);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['action'])->toBe('up');
});

test('a change that matches what runs still waits for a scale being made', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3])->assertOk();

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 1])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'shop is already being scaled. Try again once that’s finished.']);
    expect(AppScaling::setting($machine->fresh(), 'shop')['replicas'])->toBe(3);
});

test('holds that differ only in their numbers count up one row', function () {
    [, $machine] = scaledApp();
    AppScaling::record($machine, 'shop', 'hold', 3, 3, ScalingReason::of('CPU is :cpu% a copy, near the :target% target.', ['cpu' => 54.2, 'target' => 60]), ['cpu' => 54.2]);
    AppScaling::record($machine, 'shop', 'hold', 3, 3, ScalingReason::of('CPU is :cpu% a copy, near the :target% target.', ['cpu' => 51.9, 'target' => 60]), ['cpu' => 51.9]);

    $event = AppScalingEvent::query()->sole();
    expect($event->repeats)->toBe(2)
        ->and($event->reason)->toBe('CPU is 51.9% a copy, near the 60% target.')
        ->and($event->metrics['cpu'])->toEqual(51.9);
});

test('the autoscaler waits on a memory refusal below the minimum too, and while another app on the machine scales', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 3, max: 6, target: 60);
    runningCopies($machine, 1, cpu: 1.0);
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'failed',
        'log' => [], 'error' => ['phase' => 'memory', 'message' => 'none fit'], 'finished_at' => now()->subMinute(),
        'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 3]],
    ]);
    AppScaling::record($machine, 'shop', 'up', 1, 3, 'Below the minimum of 3.', job: $job);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: web-1 said it hasn’t the memory for another copy.');

    $this->travel(11)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'blog', 'state' => 'running',
        'log' => [], 'command' => ['job' => ['type' => 'scale', 'service' => 'blog', 'replicas' => 2]],
    ]);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Below the minimum of 3. Holding steady: blog is being scaled on web-1.');
});

test('a deploy counts as a change, so new copies’ first minutes never scale an app down', function () {
    [$workspace, $machine, , $live] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 4);
    runningCopies($machine, 4, cpu: 2.5);
    $live->forceFill(['finished_at' => now()->subMinutes(2), 'result' => ['replicas' => 4]])->save();

    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())
        ->toBe('CPU peaked at 10% a copy, so one fewer would do, but the last change was under 10 minutes ago.');
});

test('a held deploy, and a deploy tried again, carry the copies the app should run now', function () {
    [$workspace, $machine, , $live] = scaledApp();
    $settings = ['shop' => ['scaling' => ['mode' => 'manual', 'replicas' => 3]]];
    $machine->forceFill(['app_settings' => $settings])->save();
    $live->forceFill(['command' => ['job' => [...$live->command['job'], 'replicas' => 9]]])->save();

    app(DaemonJobQueue::class)->retry($live->fresh(), $workspace->owner);
    expect(sentScaleJobs('deploy')[0]['replicas'])->toBe(3);

    $held = app(DaemonJobQueue::class)->deploy($machine->fresh(), $workspace->owner, $live->command['job'], hold: true);
    $settings['shop']['scaling']['replicas'] = 2;
    $machine->forceFill(['app_settings' => $settings])->save();
    app(DaemonJobQueue::class)->release($held->fresh());
    expect(sentScaleJobs('deploy')[1]['replicas'])->toBe(2);
});

test('one app’s failure is reported and the autoscaler carries on with the next', function () {
    Exceptions::fake();
    [$workspace, $first] = scaledApp();
    autoscaleOn($first, $workspace->owner, min: 2, max: 4);
    [$other, $second] = scaledApp();
    autoscaleOn($second, $other->owner, min: 2, max: 4);
    DaemonJob::creating(function (DaemonJob $job) use ($first) {
        if ($job->machine_id === $first->id) {
            throw new LogicException('boom');
        }
    });

    $done = app(Autoscaler::class)->run();

    Exceptions::assertReported(LogicException::class);
    expect($done['up'])->toBe(1)
        ->and(DaemonJob::query()->where('kind', 'scale')->where('machine_id', $second->id)->sole()->command['job']['replicas'])->toBe(2);
});

test('a scale down needs usage over the whole ten minutes, and over its maximum goes down even after a memory refusal', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 4);
    // Only the last two minutes reported, after a gap.
    runningCopies($machine, 4, cpu: 2.5, seconds: 120);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())
        ->toBe('Holding steady: usage doesn’t cover the last 10 minutes yet, so it can’t tell one fewer copy would do.');

    // From both ends of the window, with the minutes between missing.
    $now = now()->getTimestamp();
    foreach (range(1, 4) as $n) {
        foreach ([$now - 590, $now - 575] as $ts) {
            ServiceSample::query()->insert(['machine_id' => $machine->id, 'service' => 'docker:'.str_pad((string) $n, 12, '0', STR_PAD_LEFT), 'ts' => $ts, 'cpu' => 2.5]);
        }
    }
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())
        ->toBe('Holding steady: usage doesn’t cover the last 10 minutes yet, so it can’t tell one fewer copy would do.');

    autoscaleOn($machine, $workspace->owner, min: 1, max: 3, target: 60);
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'failed',
        'log' => [], 'error' => ['phase' => 'memory', 'message' => 'none fit'], 'finished_at' => now()->subMinute(),
        'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 5]],
    ]);
    AppScaling::record($machine, 'shop', 'up', 4, 5, 'spike', job: $job);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop'))->toMatchArray(['action' => 'down', 'from' => 4, 'to' => 3]);
});

test('copies aren’t added by hand while another app on the machine is being scaled', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1);
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'blog', 'state' => 'running',
        'log' => [], 'command' => ['job' => ['type' => 'scale', 'service' => 'blog', 'replicas' => 2]],
    ]);

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'blog is being scaled on web-1. Add copies once that’s finished.']);
});

test('with no daemon release set for scaling, no machine scales and apps have no Scaling tab', function () {
    [$workspace, $machine, $url] = scaledApp();
    expect(AppPage::props($machine, 'shop')['canScale'])->toBeTrue();

    config()->set('daemon.scaling_since', null);
    expect(DaemonJobQueue::canScale($machine))->toBeFalse()
        ->and(AppPage::props($machine, 'shop')['canScale'])->toBeFalse();
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable();
    expect(sentScaleJobs())->toBe([]);
});

test('the workspace’s copy limit caps what can be set, and brings down an app set higher', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1);
    app()->instance(Entitlements::class, new class(app(Entitlements::class)) implements Entitlements
    {
        public function __construct(private Entitlements $plans) {}

        public function active(Workspace $workspace): bool
        {
            return $this->plans->active($workspace);
        }

        public function has(Workspace $workspace, Feature $feature): bool
        {
            return $this->plans->has($workspace, $feature);
        }

        public function limit(Workspace $workspace, Limit $limit): ?int
        {
            return $limit === Limit::AppCopies ? 3 : $this->plans->limit($workspace, $limit);
        }
    });

    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 4])->assertUnprocessable()
        ->assertJsonValidationErrors(['replicas' => 'Run between 1 and 3 copies.']);
    $this->actingAs($workspace->owner)->getJson($url)->assertOk()->assertJsonPath('max', 3);

    autoscaleOn($machine, $workspace->owner, min: 2, max: 8);
    expect(AppScaling::setting($machine->fresh(), 'shop'))->toMatchArray(['min' => 2, 'max' => 3]);
    setReplicas($machine, 5);
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop'))->toMatchArray(['action' => 'down', 'from' => 5, 'to' => 3]);
});

test('a save waits for the autoscaler, and the autoscaler skips an app being saved', function () {
    [$workspace, $machine, $url] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 4);
    runningCopies($machine, 1);

    AppScaling::$lockWait = 0;
    $lock = AppScaling::lock($machine, 'shop');
    expect($lock->get())->toBeTrue();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toBe([]);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors(['scaling' => 'shop is already being scaled. Try again once that’s finished.']);

    $lock->release();
    AppScaling::$lockWait = 5;
    app(Autoscaler::class)->run();
    expect(sentScaleJobs()[0]['replicas'])->toBe(2);
});

test('copies that stopped are started again, for an app on auto and one scaled by hand', function () {
    [$workspace, $machine, $url] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6, target: 60);
    setReplicas($machine, 3);
    runningCopies($machine, 2, cpu: 30.0);

    // Too soon after the last change to tell: it may still be starting.
    $machine->forceFill(['inventory_scanned_at' => now()->subMinutes(59)])->save();
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())->toBe('Holding steady: usage is missing for 1 of 3 copies.');

    $machine->forceFill(['inventory_scanned_at' => now()])->save();
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop'))->toMatchArray([
        'action' => 'up', 'from' => 2, 'to' => 3,
    ]);

    // By hand: the number set is sent again, and logged.
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 3])->assertOk();
    expect(sentScaleJobs())->toBe([])
        ->and(AppScaling::setting($machine->fresh(), 'shop')['userId'])->toBe($workspace->owner_id);
    $this->artisan('apps:autoscale')->expectsOutputToContain('Scaled 1 app(s) up')->assertSuccessful();
    expect(sentScaleJobs()[0]['replicas'])->toBe(3)
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'from_replicas', 'to_replicas', 'reason']))->toBe([
            'action' => 'up', 'from_replicas' => 2, 'to_replicas' => 3, 'reason' => '1 of the app’s copies stopped: starting one again.',
        ]);

    // While that runs, and once all run, nothing more is sent.
    $this->artisan('apps:autoscale')->assertSuccessful();
    DaemonJob::query()->where('kind', 'scale')->where('state', 'queued')->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 3]), 'finished_at' => now()]);
    runningCopies($machine->fresh(), 3);
    $this->travel(3)->minutes();
    $machine->forceFill(['inventory_scanned_at' => now(), 'last_seen_at' => now()])->save();
    $this->artisan('apps:autoscale')->assertSuccessful();
    expect(sentScaleJobs())->toHaveCount(1);
});

test('copies that keep stopping are started again three times in half an hour, then it holds', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 1, max: 6);
    setReplicas($machine, 3);
    runningCopies($machine, 2, cpu: 30.0);

    foreach (range(1, 3) as $try) {
        $machine->forceFill(['inventory_scanned_at' => now(), 'last_seen_at' => now()])->save();
        app(Autoscaler::class)->run();
        expect(sentScaleJobs())->toHaveCount($try);
        // It started, and the copy stopped again.
        DaemonJob::query()->where('kind', 'scale')->where('state', 'queued')->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 3]), 'finished_at' => now()]);
        $this->travel(3)->minutes();
    }
    $machine->forceFill(['inventory_scanned_at' => now(), 'last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(3)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)->toBe('Holding steady: copies stopped again after being started 3 times in 30 minutes. Check the app’s logs.');
});

test('a copy limit left empty in a self-hosted panel’s .env is no limit', function () {
    config()->set('serveros.self_hosted.app_copies', '');
    expect((new SelfHostedEntitlements)->limit(Workspace::factory()->create(), Limit::AppCopies))->toBeNull();
    config()->set('serveros.self_hosted.app_copies', '4');
    expect((new SelfHostedEntitlements)->limit(Workspace::factory()->create(), Limit::AppCopies))->toBe(4);
});

test('copies set by hand are never started again over a limit lowered since', function () {
    [$workspace, $machine, $url] = scaledApp();
    runningCopies($machine, 1);
    $this->actingAs($workspace->owner)->putJson($url, ['mode' => 'manual', 'replicas' => 5])->assertOk();
    DaemonJob::query()->where('kind', 'scale')->update(['state' => 'succeeded', 'result' => json_encode(['replicas' => 5]), 'finished_at' => now()->subMinutes(10)]);
    config()->set('serveros.self_hosted.app_copies', 3);
    app()->instance(Entitlements::class, new SelfHostedEntitlements);
    runningCopies($machine->fresh(), 2);
    $machine->forceFill(['inventory_scanned_at' => now()])->save();

    app(Autoscaler::class)->run();
    expect(sentScaleJobs()[1]['replicas'])->toBe(3);
});

test('a scale up that keeps failing waits longer each time, then holds', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 3, max: 6);
    runningCopies($machine, 1);
    $fail = function () {
        DaemonJob::query()->where('kind', 'scale')->where('state', 'queued')
            ->update(['state' => 'failed', 'error' => json_encode(['phase' => 'health', 'message' => 'the copy never answered']), 'finished_at' => now()]);
    };

    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(1);
    $fail();

    // Failed once: it waits 2 minutes.
    $this->travel(1)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(1)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)
        ->toBe('Below the minimum of 3. Holding steady: the last scale-up failed, so it waits 2 minutes before trying again.');
    $this->travel(2)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(2);
    $fail();

    // Twice: 4 minutes.
    $this->travel(3)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(2);
    $this->travel(2)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(3);
    $fail();

    // Three in a row: it holds until they're half an hour old.
    $this->travel(10)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toHaveCount(3)
        ->and(AppScalingEvent::query()->latest('id')->first()->reason)
        ->toBe('Below the minimum of 3. Holding steady: the last 3 scale-ups failed within 30 minutes. Check the failed jobs and the app’s logs.');
});

test('removing the app takes its scaling and log with it, and removing an older release doesn’t', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 4);
    runningCopies($machine, 2);
    AppScaling::record($machine, 'shop', 'up', 1, 2, 'earlier');
    $remove = function (string $key) use ($machine, $workspace) {
        $job = app(DaemonJobQueue::class)->queue($machine->fresh(), $workspace->owner, 'service_remove', ['type' => 'service_remove', 'service' => $key, 'delete_data' => false, 'delete_adopted_volumes' => false], $key);
        $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
            'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded', 'log' => ['ok'], 'result' => []]]],
        ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    };

    // An older release of it.
    $inventory = $machine->fresh()->inventory;
    $inventory['services'][] = ['key' => 'docker:old', 'name' => 'serveros-shop-bbbbbbbbbbbb', 'kind' => 'app', 'manager' => 'docker', 'status' => 'exited', 'ports' => []];
    $machine->forceFill(['inventory' => $inventory])->save();
    $remove('docker:old');
    expect(AppScaling::setting($machine->fresh(), 'shop')['mode'])->toBe('auto')
        ->and(AppScalingEvent::query()->count())->toBe(1);

    // The app itself.
    $remove('docker:000000000001');
    expect($machine->fresh()->app_settings['shop'] ?? [])->not->toHaveKey('scaling')
        ->and(AppScalingEvent::query()->count())->toBe(0);
});

test('schedules can’t be added to a scaled app', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 4);

    $this->actingAs($workspace->owner)
        ->putJson($workspace->url().'/machines/'.$machine->id.'/apps/shop/schedules', ['schedules' => [['command' => 'php artisan report', 'cron' => '@daily']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schedules' => 'This app runs as several copies, and each would run its schedules. Turn off its scaling first, or move them to an app of their own.']);
});

test('with no daemon release set for scaling, the autoscaler reads nothing', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 4);
    config()->set('daemon.scaling_since', null);

    DB::enableQueryLog();
    expect(app(Autoscaler::class)->run())->toBe(['up' => 0, 'down' => 0, 'held' => 0])
        ->and(DB::getQueryLog())->toBe([]);
});

test('a scaled app counts as one service, and a copy that stops raises no alert', function () {
    Notification::fake();
    [$workspace, $machine] = scaledApp();
    runningCopies($machine, 3);
    $machine = $machine->fresh();
    expect(ServiceLabels::shownCount($machine, $machine->inventory['services']))->toBe(1);

    $state = ['running' => ['docker:000000000001', 'docker:000000000002', 'docker:000000000003']];
    $inventory = $machine->inventory;
    $inventory['services'][2]['status'] = 'stopped';
    $machine->forceFill(['inventory' => $inventory])->save();
    app(ServiceWatcher::class)->check($machine, $state);

    expect($state['down'])->toBe([]);
    Notification::assertNothingSent();
});

test('the scaling log reads in the reader’s language', function () {
    [$workspace, $machine, $url] = scaledApp();
    AppScaling::record($machine, 'shop', 'hold', 2, 2, ScalingReason::of('Holding steady: :machine isn’t reporting.', ['machine' => 'web-1']));
    $workspace->owner->forceFill(['locale' => 'es'])->save();
    app()->setLocale('es');

    expect(AppScalingEvent::query()->sole()->reason)->toBe('Holding steady: web-1 isn’t reporting.');
    $this->actingAs($workspace->owner)->getJson($url)->assertOk()
        ->assertJsonPath('events.0.reason', __('Holding steady: :machine isn’t reporting.', ['machine' => 'web-1'], 'es'))
        ->assertJsonPath('events.0.reason', fn (string $reason) => $reason !== 'Holding steady: web-1 isn’t reporting.');
});

test('a deploy, or saving the settings again, starts the count of failed scale ups over', function (string $how) {
    [$workspace, $machine, , $live] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 3, max: 6);
    runningCopies($machine, 1);
    // Three scale ups failed in the last few minutes.
    foreach (range(1, 3) as $n) {
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'scale', 'service' => 'shop', 'state' => 'failed',
            'log' => [], 'error' => ['phase' => 'health', 'message' => 'the copy never answered'], 'finished_at' => now()->subMinutes(10 - $n),
            'command' => ['job' => ['type' => 'scale', 'service' => 'shop', 'replicas' => 3]]]);
        AppScaling::record($machine, 'shop', 'up', 1, 3, 'Below the minimum of 3.', job: $job)->forceFill(['created_at' => now()->subMinutes(11 - $n)])->save();
    }
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop')['reason']->english())
        ->toBe('Below the minimum of 3. Holding steady: the last 3 scale-ups failed within 30 minutes. Check the failed jobs and the app’s logs.');

    match ($how) {
        'deployed again' => DaemonJob::query()->create([...$live->only(['machine_id', 'user_id', 'kind', 'service', 'state', 'log', 'result', 'command']),
            'id' => (string) Str::uuid(), 'finished_at' => now()]),
        'saved again' => AppScaling::record($machine, 'shop', 'manual', 1, 1, 'Auto-scaling is on: 3 to 6 copies, aiming for 60% CPU a copy.', user: $workspace->owner),
    };
    expect(app(Autoscaler::class)->decide($machine->fresh(), 'shop'))->toMatchArray(['action' => 'up', 'from' => 1, 'to' => 3]);
})->with(['deployed again', 'saved again']);

test('an app whose containers went without a removal has its scaling turned off, once its machine’s list is complete and late enough', function () {
    [$workspace, $machine] = scaledApp();
    autoscaleOn($machine, $workspace->owner, min: 2, max: 4);
    $other = ['key' => 'docker:other0000001', 'name' => 'redis', 'kind' => 'container', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'origin' => 'found', 'details' => []];
    $list = fn (bool $complete) => $machine->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => $complete, 'listeners' => [], 'services' => [$other]], 'inventory_scanned_at' => now()])->save();

    // A list that isn't complete, or comes just after a deploy, says nothing.
    $list(false);
    expect(Autoscaler::vanished($machine->fresh(), 'shop'))->toBeFalse();
    $list(true);
    $deploy = DaemonJob::query()->where('kind', 'deploy')->sole();
    $deploy->forceFill(['finished_at' => now()->subMinute()])->save();
    expect(Autoscaler::vanished($machine->fresh(), 'shop'))->toBeFalse();
    $deploy->forceFill(['finished_at' => now()->subHour()])->save();

    app(Autoscaler::class)->run();
    expect(sentScaleJobs())->toBe([])
        ->and($machine->fresh()->app_settings['shop'] ?? [])->not->toHaveKey('scaling')
        ->and(AppScalingEvent::query()->latest('id')->first()->only(['action', 'reason']))
        ->toBe(['action' => 'refused', 'reason' => 'Scaling was turned off: web-1 no longer runs any container of shop. Deploy it again to scale it.']);
});

test('one machine’s odd app settings never stop the autoscaler for the others', function () {
    [$workspace, $first] = scaledApp();
    $first->forceFill(['app_settings' => ['junk' => 'text', 'other' => ['scaling' => 'on']]])->save();
    [$other, $second] = scaledApp();
    autoscaleOn($second, $other->owner, min: 2, max: 4);

    $done = app(Autoscaler::class)->run();

    expect($done['up'])->toBe(1)
        ->and(DaemonJob::query()->where('kind', 'scale')->where('machine_id', $second->id)->sole()->command['job']['replicas'])->toBe(2);
});
