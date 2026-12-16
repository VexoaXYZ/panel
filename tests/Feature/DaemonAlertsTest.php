<?php

use App\Models\Activity;
use App\Models\Machine;
use App\Notifications\MonitorAlert;
use App\Support\Activity\ActivityLine;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $this->machine = Machine::factory()->create(['uid' => (string) Str::uuid(), 'name' => 'web-1', 'inventory' => [
        'services' => [['key' => 'docker:abcdef123456', 'name' => 'shop']],
        'certificates' => [['path' => '/shop.pem', 'names' => ['shop.test']]],
    ]]);
    $this->certificate = ['kind' => 'certificate_expiring', 'data' => ['path' => '/shop.pem', 'not_after' => (string) now()->addDays(3)->timestamp]];
    $this->oom = ['kind' => 'oom_kill', 'service' => 'docker:abcdef123456', 'data' => ['finished_at' => '2026-11-01T12:34:56.123456789Z']];
});

/** @param  array<string, mixed>  ...$events */
function ingestAlerts(Machine $machine, array ...$events): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => array_map(fn ($event) => ['v' => 1, 'kind' => 'event', 'payload' => $event], $events),
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk()->assertJson(['ok' => true]);
}

test('certificate retries stay quiet until the certificate expires', function () {
    $this->freezeTime();
    $this->certificate['data']['not_after'] = (string) now()->addHour()->timestamp;
    ingestAlerts($this->machine, $this->certificate);
    ingestAlerts($this->machine, $this->certificate);

    $warning = Activity::where('action', 'machine.certificate_expiring')->sole();
    expect($warning->machine_id)->toBe($this->machine->id)
        ->and($warning->subject)->toBe('shop.test')
        ->and($warning->meta['severity'])->toBe('warning')
        ->and(ActivityLine::describe($warning, false))->toMatchArray(['after' => 'within 24 hours', 'tone' => 'warn', 'leads' => true]);
    Notification::assertSentTo($this->machine->workspace->owner, MonitorAlert::class,
        fn ($alert) => $alert->subject === 'The certificate for shop.test on web-1 expires within 24 hours');

    $this->travel(1)->hour();
    ingestAlerts($this->machine, $this->certificate);
    $expired = Activity::where('action', 'machine.certificate_expiring')->latest('id')->firstOrFail();
    expect($expired->meta['severity'])->toBe('critical')
        ->and(ActivityLine::describe($expired, false))->toMatchArray(['verb' => 'has expired', 'tone' => 'bad']);
    Notification::assertSentTo($this->machine->workspace->owner, MonitorAlert::class,
        fn ($alert) => str_contains($alert->subject, 'has expired'));
    Notification::assertCount(2);
});

test('a replacement leaf alerts even with the same path and expiry', function () {
    $this->freezeTime();
    $this->certificate['data']['not_after'] = (string) now()->addHour()->timestamp;
    $this->certificate['data']['leaf_sha256'] = str_repeat('a', 64);
    $copy = $this->certificate;
    $copy['data']['path'] = '/fullchain.pem';
    ingestAlerts($this->machine, $this->certificate, $copy);
    Notification::assertCount(1);

    $this->certificate['data']['leaf_sha256'] = str_repeat('b', 64);
    ingestAlerts($this->machine, $this->certificate, $this->certificate);
    expect(Activity::where('action', 'machine.certificate_expiring')->count())->toBe(2);
    Notification::assertCount(2);

    $this->travel(1)->hour();
    ingestAlerts($this->machine, $this->certificate);
    Notification::assertCount(3);
});

test('an out of memory kill uses the event name before inventory lists the container', function () {
    $this->oom['service'] = 'docker:123456abcdef';
    $this->oom['data']['name'] = 'worker-1';
    ingestAlerts($this->machine, $this->oom);

    expect(Activity::where('action', 'service.oom_kill')->sole()->subject)->toBe('worker-1');
    Notification::assertSentTo($this->machine->workspace->owner, MonitorAlert::class,
        fn ($alert) => $alert->subject === 'worker-1 ran out of memory on web-1');
});

test('an out of memory kill alerts once per container finish time', function () {
    ingestAlerts($this->machine, $this->oom, $this->oom);
    $kill = Activity::where('action', 'service.oom_kill')->sole();
    expect($kill->subject)->toBe('shop')
        ->and($kill->meta['key'])->toBe('docker:abcdef123456')
        ->and(ActivityLine::describe($kill, false))->toMatchArray(['tone' => 'bad', 'leads' => true]);
    Notification::assertSentTo($this->machine->workspace->owner, MonitorAlert::class,
        fn ($alert) => $alert->subject === 'shop ran out of memory on web-1' && str_ends_with($alert->url, '/services/docker:abcdef123456'));

    $this->oom['data']['finished_at'] = '2026-11-01T12:34:56.123456790Z';
    ingestAlerts($this->machine, $this->oom);
    Notification::assertCount(2);
});

test('an inventory later in the batch names the certificate and service', function () {
    $this->oom['data']['name'] = 'old-shop';
    $inventory = $this->machine->inventory;
    $inventory['certificates'][0]['names'] = ['new.test'];
    $inventory['services'][0]['name'] = 'new-shop';
    $inventory['listeners'] = [];
    $inventory['scanned_at'] = now()->timestamp;
    $this->postJson('/api/gateway/machines/'.$this->machine->uid.'/ingest', ['envelopes' => [
        ['v' => 1, 'kind' => 'event', 'payload' => $this->certificate],
        ['v' => 1, 'kind' => 'event', 'payload' => $this->oom],
        ['v' => 1, 'kind' => 'inventory', 'payload' => $inventory],
    ]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    Notification::assertSentTo($this->machine->workspace->owner, MonitorAlert::class,
        fn ($alert) => $alert->subject === 'The certificate for new.test on web-1 expires in 3 days');
    expect(Activity::where('action', 'service.oom_kill')->sole()->subject)->toBe('new-shop');
});

test('maintenance suppresses both daemon alerts', function () {
    $this->machine->forceFill(['maintenance_until' => now()->addHour()])->save();
    ingestAlerts($this->machine, $this->certificate, $this->oom);
    Notification::assertNothingSent();
    expect(Activity::count())->toBe(0);
});

test('muting monitors and services keeps activities with fallback names', function () {
    $this->machine->workspace->forceFill(['alert_muted' => ['monitors', 'services']])->save();
    $this->machine->forceFill(['inventory' => null])->save();
    ingestAlerts($this->machine, $this->certificate, $this->oom);
    Notification::assertNothingSent();
    expect(Activity::where('action', 'machine.certificate_expiring')->sole()->subject)->toBe('/shop.pem')
        ->and(Activity::where('action', 'service.oom_kill')->sole()->subject)->toBe('docker:abcdef123456');
});

test('unknown and malformed events are ignored', function () {
    ingestAlerts($this->machine,
        ['kind' => 'future_event'],
        ['kind' => 'certificate_expiring', 'data' => ['path' => '/shop.pem', 'not_after' => (string) now()->addDays(15)->timestamp]],
        ['kind' => 'certificate_expiring', 'data' => 'bad'],
        ['kind' => 'certificate_expiring', 'data' => ['path' => [], 'not_after' => '123']],
        ['kind' => 'certificate_expiring', 'data' => ['path' => '/shop.pem', 'not_after' => 'tomorrow']],
        ['kind' => 'oom_kill', 'data' => $this->oom['data']],
        ['kind' => 'oom_kill', 'service' => [], 'data' => $this->oom['data']],
        ['kind' => 'oom_kill', 'service' => 'docker:shop', 'data' => ['finished_at' => '2026-02-31T01:00:00Z']],
    );
    Notification::assertNothingSent();
    expect(Activity::count())->toBe(0);
});
