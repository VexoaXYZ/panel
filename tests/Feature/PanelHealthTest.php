<?php

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Health\PanelDisk;
use App\Support\Health\PanelHealth;
use App\Support\Health\TlsCertificates;
use App\Support\Heartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

const TUNNEL_READY = 'http://cloudflared:20241/ready';

beforeEach(function () {
    $this->freezeTime();
    config(['serveros.edition' => 'self-hosted', 'app.url' => 'https://panel.example.com', 'serveros.tunnel' => null]);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Heartbeat::Scheduler->record();
    $this->disk = new class extends PanelDisk
    {
        public ?int $percent = 89;

        public function usedPercent(): ?int
        {
            return $this->percent;
        }
    };
    app()->instance(PanelDisk::class, $this->disk);
    $this->certs = fakeCertificate(now()->addDays(60), 'Let’s Encrypt');
});

/** @return object{asked: list<array{string, int}>} */
function fakeCertificate(?DateTimeInterface $expires, ?string $issuer = null): object
{
    $fake = new class extends TlsCertificates
    {
        /** @var list<array{string, int}> */
        public array $asked = [];

        public ?array $answer = null;

        public function fetch(string $host, int $port): ?array
        {
            $this->asked[] = [$host, $port];

            return $this->answer;
        }
    };
    $fake->answer = $expires === null ? null : ['expiresAt' => $expires->getTimestamp(), 'issuer' => $issuer];
    app()->instance(TlsCertificates::class, $fake);

    return $fake;
}

function healthUrl(Workspace $workspace): string
{
    return $workspace->url().'/settings/general';
}

test('only the install’s admins see the panel’s health', function () {
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);

    $this->actingAs($member)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth', null));
    expect($this->certs->asked)->toBe([]);

    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.certificate.status', 'ok')
            ->where('panelHealth.certificate.host', 'panel.example.com')
            ->where('panelHealth.certificate.daysLeft', 60)
            ->where('panelHealth.certificate.issuer', 'Let’s Encrypt')
            ->where('panelHealth.disk.percent', 89)
            ->where('panelHealth.disk.low', false)
            ->where('panelHealth.scheduler.ok', true)
            ->where('panelHealth.worker', null)
            ->where('panelHealth.tunnel', null));
    expect($this->certs->asked)->toBe([['panel.example.com', 443]]);

    config(['serveros.edition' => 'cloud']);
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth', null));
});

test('the certificate is read once an hour, not on every visit', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    expect($this->certs->asked)->toHaveCount(1);

    $this->travel(61)->minutes();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    expect($this->certs->asked)->toHaveCount(2);
});

test('a certificate with fewer than 14 days left warns the admins once a day', function () {
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $this->certs->answer = ['expiresAt' => now()->addDays(9)->addHour()->getTimestamp(), 'issuer' => 'Let’s Encrypt'];

    $this->artisan('panel:check-health')->expectsOutputToContain('Fewer than 14 days left.')->assertFailed();
    $this->artisan('panel:check-health')->assertFailed();

    $warning = Activity::query()->where('action', 'panel.certificate_expiring')->sole();
    expect($warning->workspace_id)->toBe($workspace->id)
        ->and(ActivityLine::sentence($warning))->toBe('panel.example.com has an HTTPS certificate that expires in 9 days')
        ->and(PanelHealth::certificate()['status'])->toBe('expiring')
        ->and(Activity::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

    $this->travel(25)->hours();
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->where('action', 'panel.certificate_expiring')->count())->toBe(2);
});

test('an expired certificate says so', function () {
    $this->certs->answer = ['expiresAt' => now()->subDay()->getTimestamp(), 'issuer' => 'Let’s Encrypt'];
    Workspace::factory()->create();

    $this->artisan('panel:check-health')->assertFailed();

    expect(PanelHealth::certificate())->toMatchArray(['status' => 'expired', 'daysLeft' => 0])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.certificate_expiring')->sole()))
        ->toBe('panel.example.com has an expired HTTPS certificate');
});

test('a healthy certificate, Caddy’s short local one or none at all doesn’t warn', function (?array $answer, string $status) {
    Workspace::factory()->create();
    $this->certs->answer = $answer;

    $this->artisan('panel:check-health')->assertSuccessful();

    expect(PanelHealth::certificate()['status'])->toBe($status)
        ->and(Activity::query()->where('action', 'panel.certificate_expiring')->exists())->toBeFalse();
})->with([
    'valid for months' => [fn () => ['expiresAt' => now()->addDays(80)->getTimestamp(), 'issuer' => 'Let’s Encrypt'], 'ok'],
    'local' => [fn () => ['expiresAt' => now()->addHours(11)->getTimestamp(), 'issuer' => 'Caddy Local Authority - ECC Intermediate'], 'local'],
    'unreachable' => [null, 'unreachable'],
]);

test('a panel on plain http has no certificate to read', function () {
    config(['app.url' => 'http://panel.example.com']);

    expect(PanelHealth::certificate(fresh: true)['status'])->toBe('plain')
        ->and($this->certs->asked)->toBe([]);
});

test('behind a Cloudflare Tunnel, Cloudflare does HTTPS and cloudflared says whether it’s connected', function () {
    config(['serveros.tunnel' => 'cloudflare']);
    $workspace = Workspace::factory()->create();
    Http::fake([TUNNEL_READY => Http::response(['status' => 200, 'readyConnections' => 4, 'connectorId' => 'a54c7280'])]);

    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.certificate.status', 'cloudflare')
            ->where('panelHealth.tunnel.status', 'connected')
            ->where('panelHealth.tunnel.connections', 4));
    expect($this->certs->asked)->toBe([]);
    Http::assertSentCount(1);
});

test('a tunnel with no connections is down, and an unreachable cloudflared is unknown', function () {
    config(['serveros.tunnel' => 'cloudflare']);

    // What cloudflared answers while it can't reach Cloudflare.
    Http::fake([TUNNEL_READY => Http::response(['status' => 503, 'readyConnections' => 0, 'connectorId' => 'a54c7280'], 503)]);
    expect(PanelHealth::tunnel(fresh: true))->toMatchArray(['status' => 'down', 'connections' => 0]);

    Http::swap(new Factory);
    Http::fake([TUNNEL_READY => fn () => throw new ConnectionException('Could not resolve host: cloudflared')]);
    expect(PanelHealth::tunnel(fresh: true))->toMatchArray(['status' => 'unknown', 'connections' => null]);

    Http::swap(new Factory);
    Http::fake([TUNNEL_READY => Http::response('Not found', 404)]);
    expect(PanelHealth::tunnel(fresh: true)['status'])->toBe('unknown');
});

test('the check runs every hour on self-hosted installs only', function () {
    $scheduled = fn () => collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'panel:check-health'));

    // The test app boots as ServerOS Cloud, so the schedule has no check yet.
    expect($scheduled())->toBeEmpty();

    require base_path('routes/console.php');

    expect($scheduled())->toHaveCount(1)
        ->and($scheduled()->first()->expression)->toBe('47 * * * *');
});

test('each host warning reaches only install admins once a day, even with an expiring certificate', function () {
    $owner = Workspace::factory()->create();
    $admin = Workspace::factory()->create(['owner_id' => User::factory()->create(['is_admin' => true])]);
    $other = Workspace::factory()->create();
    config(['queue.default' => 'database']);
    $this->disk->percent = 90;
    fakeCertificate(now()->addDays(5));
    $this->travel(3)->minutes();

    $this->actingAs($owner->owner)->get(healthUrl($owner))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.disk.percent', 90)
            ->where('panelHealth.disk.low', true)
            ->where('panelHealth.scheduler.ok', false)
            ->where('panelHealth.scheduler.last_run', now()->subMinutes(3)->toIso8601String())
            ->where('panelHealth.worker.ok', false)
            ->where('panelHealth.worker.last_run', null));

    $this->artisan('panel:check-health')->assertFailed();
    $this->travel(23)->hours();
    $this->artisan('panel:check-health')->assertFailed();

    $warnings = [
        'panel.disk_full' => 'ServerOS is running out of disk 90% full',
        'panel.scheduler_stopped' => 'ServerOS has no recent scheduler heartbeat',
        'panel.worker_stopped' => 'ServerOS has no recent queue worker heartbeat',
    ];
    foreach ($warnings as $action => $sentence) {
        $entries = Activity::query()->where('action', $action)->get();
        expect($entries->pluck('workspace_id')->all())->toEqualCanonicalizing([$owner->id, $admin->id])
            ->and(ActivityLine::sentence($entries->first()))->toBe($sentence);
    }
    expect(Activity::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

    $this->travel(2)->hours();
    $this->artisan('panel:check-health')->assertFailed();
    foreach (array_keys($warnings) as $action) {
        expect(Activity::query()->where('action', $action)->count())->toBe(4);
    }
});

test('a live worker and scheduler do not warn, including when disk usage is unavailable', function (?int $percent) {
    Workspace::factory()->create();
    config(['queue.default' => 'database']);
    $this->disk->percent = $percent;
    event(new Looping('database', 'default'));
    $this->travel(179)->seconds();

    $this->artisan('panel:check-health')->assertSuccessful();
    expect(PanelHealth::host()['worker']['ok'])->toBeTrue()
        ->and(Activity::query()->whereLike('action', 'panel.%')->exists())->toBeFalse();
})->with([89, null]);

test('the worker can warn while the scheduler cannot run its own check', function () {
    Workspace::factory()->create();
    config(['queue.default' => 'database']);
    $this->travel(3)->minutes();
    event(new Looping('database', 'default'));
    expect(Activity::query()->where('action', 'panel.scheduler_stopped')->count())->toBe(1);
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.scheduler_stopped');
});

test('hosted installs skip the worker heartbeat and all panel warnings even on a manual run', function () {
    Workspace::factory()->create();
    config(['serveros.edition' => 'cloud', 'queue.default' => 'database']);
    $this->disk->percent = 99;
    Cache::forget(Heartbeat::Scheduler->value);
    event(new Looping('database', 'default'));

    $this->artisan('panel:check-health')->assertSuccessful();
    expect($this->certs->asked)->toBe([])
        ->and(Heartbeat::Worker->status()['last_run'])->toBeNull()
        ->and(Activity::query()->whereLike('action', 'panel.%')->exists())->toBeFalse();
});

test('a missing scheduler gets three minutes to start while an idle worker keeps checking in', function () {
    Workspace::factory()->create();
    config(['queue.default' => 'database']);
    Cache::forget(Heartbeat::Scheduler->value);
    event(new Looping('database', 'default'));
    expect(Activity::query()->where('action', 'panel.scheduler_stopped')->exists())->toBeFalse();

    $this->travel(3)->minutes();
    event(new Looping('database', 'default'));
    expect(Heartbeat::Worker->status()['ok'])->toBeTrue()
        ->and(Activity::query()->where('action', 'panel.scheduler_stopped')->count())->toBe(1);
});

test('a stale worker fails the check until it checks in on the configured connection', function () {
    Workspace::factory()->create();
    config(['queue.default' => 'database']);
    event(new Looping('database', 'default'));
    $this->travel(3)->minutes();
    Heartbeat::Scheduler->record();
    event(new Looping('redis', 'default'));

    $this->artisan('panel:check-health')->expectsOutputToContain('No recent queue worker heartbeat.')->assertFailed();
    expect(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.worker_stopped');

    event(new Looping('database', 'default'));
    $this->artisan('panel:check-health')->assertSuccessful();
});
