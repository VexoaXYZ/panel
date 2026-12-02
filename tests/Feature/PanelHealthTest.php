<?php

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Health\PanelHealth;
use App\Support\Health\TlsCertificates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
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
