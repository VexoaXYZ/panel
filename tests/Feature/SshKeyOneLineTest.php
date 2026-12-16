<?php

use App\Enums\Plan;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSshAccess;
use App\Models\Workspace;
use App\Support\Machines\SshAccess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

const ONE_LINE_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAID3ubrWIidC40h+ZxYSYIaudOGNpgpQmmMymSHis6Jzp';

test('a key is sent as it is when it is one line, and as its type and body when it isn’t', function () {
    expect(SshAccess::oneLine(ONE_LINE_KEY.' sam@laptop'))->toBe(ONE_LINE_KEY.' sam@laptop')
        ->and(SshAccess::oneLine(ONE_LINE_KEY." sam\ncommand=\"id\" ssh-ed25519 AAAA other"))->toBe(ONE_LINE_KEY)
        ->and(SshAccess::oneLine(ONE_LINE_KEY."\tsam\r\nssh-rsa AAAA"))->toBe(ONE_LINE_KEY)
        ->and(fn () => SshAccess::oneLine("\nssh-ed25519 AAAA"))->toThrow(RuntimeException::class);
});

test('removing access whose stored key has a second line sends the machine one line', function () {
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response(null, 404)]);
    Notification::fake();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '10.0.0.5']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.51', 'facts' => [], 'inventory' => ['services' => []]])->save();
    $parsed = SshAccess::parseKey(ONE_LINE_KEY);
    $access = new MachineSshAccess;
    $access->forceFill([
        'workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id,
        'email' => $workspace->owner->email, 'name' => $workspace->owner->name, 'external' => false, 'login' => 'serveros',
        'public_key' => ONE_LINE_KEY." a\nssh-ed25519 AAAAsecond planted", 'key_type' => $parsed['type'], 'fingerprint' => $parsed['fingerprint'], 'key_comment' => null,
        'state' => MachineSshAccess::ACTIVE,
    ])->save();

    $this->actingAs($workspace->owner)->delete($workspace->url()."/machines/{$machine->id}/access/{$access->id}")->assertRedirect();

    expect(DaemonJob::query()->where('kind', 'ssh_key')->sole()->command['job'])
        ->toMatchArray(['user' => 'serveros', 'action' => 'remove', 'public_key' => ONE_LINE_KEY]);
});
