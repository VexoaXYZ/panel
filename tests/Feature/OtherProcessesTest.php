<?php

use App\Models\Machine;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function machineSendingOther(): Machine
{
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $machine = Machine::factory()->create();
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return $machine;
}

/** @param array<string, mixed> $payload */
function sendOther(Machine $machine, array $payload): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'telemetry', 'payload' => $payload]]], ['X-Gateway-Secret' => 'test-gateway-secret'])
        ->assertOk();
}

test('what runs outside the services is kept and shown on the machine page', function () {
    $this->travelTo('2026-12-06 12:00:00');
    $machine = machineSendingOther();

    sendOther($machine, ['samples' => [], 'other' => [
        'cpu_percent' => 53.26,
        'mem_used' => 3 << 30,
        'processes' => 212,
        'top' => [
            ['name' => 'claude', 'user' => 'deploy', 'cpu_percent' => 41.256, 'mem_used' => 1 << 30, 'processes' => 3],
            ['name' => 'kernel', 'user' => 'root', 'kernel' => true, 'cpu_percent' => 250, 'mem_used' => 0, 'processes' => 180],
            ['name' => str_repeat('x', 200), 'cpu_percent' => 'lots', 'mem_used' => 1 << 30],
            ['name' => 'bash', 'user' => 'deploy', 'cpu_percent' => 0.1, 'mem_used' => 3 << 20, 'processes' => 2],
            ['user' => 'nameless'],
            'not a group',
        ],
    ]]);

    $other = $machine->refresh()->other_processes;
    expect($other['cpu'])->toEqual(53.26)
        ->and($other['memUsed'])->toBe(3 << 30)
        ->and($other['processes'])->toBe(212)
        ->and($other['at'])->toBe(now()->getTimestamp())
        ->and($other['top'])->toHaveCount(3)
        ->and($other['top'][0])->toEqual(['name' => 'claude', 'user' => 'deploy', 'kernel' => false, 'cpu' => 41.26, 'memUsed' => 1 << 30, 'processes' => 3])
        ->and($other['top'][1]['kernel'])->toBeTrue()
        ->and($other['top'][1]['cpu'])->toEqual(100)
        ->and(mb_strlen($other['top'][2]['name']))->toBe(64)
        ->and($other['top'][2]['cpu'])->toEqual(0)
        ->and(array_column($other['top'], 'name'))->not->toContain('bash');

    $workspace = $machine->workspace;
    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('machine.otherProcesses.top.0.name', 'claude')
            ->where('machine.otherProcesses.processes', 212));
});

test('a batch that says nothing about other processes leaves the last reading alone', function () {
    $machine = machineSendingOther();
    sendOther($machine, ['samples' => [], 'other' => ['cpu_percent' => 5, 'mem_used' => 10, 'processes' => 1, 'top' => []]]);

    sendOther($machine, ['samples' => [['ts' => now()->getTimestamp(), 'service' => 'docker:abc', 'cpu_percent' => 1]]]);

    expect($machine->refresh()->other_processes['cpu'])->toEqual(5);
});

test('an old reading of other processes is not shown', function () {
    $machine = machineSendingOther();
    sendOther($machine, ['samples' => [], 'other' => ['cpu_percent' => 5, 'mem_used' => 10, 'processes' => 1, 'top' => []]]);
    expect($machine->refresh()->otherProcessesNow())->not->toBeNull();

    $this->travel(Machine::OTHER_PROCESSES_FRESH_SECS + 1)->seconds();
    $machine->forceFill(['last_seen_at' => now()])->save();

    expect($machine->refresh()->otherProcessesNow())->toBeNull();
});
