<?php

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\MachineDisks;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The df fixture as the daemon reports it: facts (device and type per mount) and telemetry (used and
 * available bytes per mount, as statvfs gives them, so a mount's total is used + available).
 *
 * @return array{facts: list<array{mount: string, device: string, fs_type: string, total_bytes: float}>, samples: list<array{mount: string, used_bytes: float, free_bytes: float, inodes_used: int, inodes_free: int, read_bytes: int, write_bytes: int}>}
 */
function zfsMachineDf(): array
{
    $bytes = fn (string $size) => $size === '0' ? 0.0 : (float) substr($size, 0, -1) * 1024 ** strpos('KMGTPE', substr($size, -1)) * 1024;
    $facts = $samples = [];
    foreach (file(__DIR__.'/../Fixtures/disks/zfs-pools.df.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#') || str_starts_with($line, 'Filesystem')) {
            continue;
        }
        [$device, $size, $used, $avail, $mount, $type] = preg_split('/\s+/', trim($line)) ?: [];
        $facts[] = ['mount' => $mount, 'device' => $device, 'fs_type' => $type, 'total_bytes' => $bytes($size)];
        $samples[] = ['mount' => $mount, 'used_bytes' => $bytes($used), 'free_bytes' => $bytes($avail), 'inodes_used' => 0, 'inodes_free' => 0, 'read_bytes' => 0, 'write_bytes' => 0];
    }

    return ['facts' => $facts, 'samples' => $samples];
}

test('the datasets of a ZFS pool count once as the pool, and a FUSE mount reporting 16E is left out', function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill(['uid' => (string) Str::uuid()])->save();
    $df = zfsMachineDf();

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [
        ['v' => 1, 'kind' => 'facts', 'payload' => ['hostname' => 'nas', 'memory_bytes' => 64 << 30, 'disks' => $df['facts']]],
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [['ts' => time(), 'cpu_percent' => 5, 'mem_used' => 1 << 30, 'disks' => $df['samples']]]]],
    ]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $G = 1 << 30;
    $T = 1 << 40;
    // appdata: 447G + 32G + 288G used by its datasets, plus the 914G they all share as free space.
    $appdataUsed = (447 + 32 + 288) * $G;
    // pool: the used bytes of its seven datasets, plus the 21T they share.
    $poolUsed = (int) (7.4 * $G) + 2 * $T + 862 * $G + 16 * $G + 14 * $T + (int) (1.1 * $T) + 407 * $G;

    $machine->refresh();
    expect($machine->disks)->toBe([
        ['mount' => '/', 'used' => 679 * $G, 'total' => (679 + 191) * $G],
        ['mount' => '/mnt/pool', 'used' => $poolUsed, 'total' => $poolUsed + 21 * $T],
        ['mount' => '/mnt/appdata', 'used' => $appdataUsed, 'total' => $appdataUsed + 914 * $G],
        ['mount' => '/mnt/fast', 'used' => 241 * $G, 'total' => 241 * $G + (int) (1.6 * $T)],
        ['mount' => '/mnt/backup', 'used' => (int) (2.1 * (1 << 20)), 'total' => (int) (2.1 * (1 << 20)) + (int) (7.2 * $T)],
    ]);

    $total = array_sum(array_column($machine->disks, 'total'));
    $used = array_sum(array_column($machine->disks, 'used'));
    // About 20 TB used of 51 TB, where every dataset counted on its own came to 19 of 104 TB
    // (and every mount, the 16E one included, to many exabytes).
    expect(round($used / $T))->toEqual(20.0)
        ->and(round($total / $T))->toEqual(51.0)
        ->and($machine->disk_percent)->toBe(78);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->has('machine.disks', 5)
            ->where('machine.disks.1.mount', '/mnt/pool')
            ->where('machine.facts.disks', fn ($disks) => collect($disks)->pluck('mount')->doesntContain('/home/me/9drive-cloud'))
            ->etc());
});

test('readings stored before pools were grouped are grouped when shown', function () {
    $df = zfsMachineDf();
    $stored = array_map(fn (array $s) => ['mount' => $s['mount'], 'used' => (int) $s['used_bytes'], 'total' => (int) min($s['used_bytes'] + $s['free_bytes'], PHP_INT_MAX)], $df['samples']);

    $once = MachineDisks::clean($stored, ['disks' => $df['facts']]);

    expect(array_column($once, 'mount'))->toBe(['/', '/mnt/pool', '/mnt/appdata', '/mnt/fast', '/mnt/backup'])
        ->and(MachineDisks::clean($once, ['disks' => $df['facts']]))->toBe($once);
});

test('a dataset mounted twice counts once, and datasets of different pools stay apart', function () {
    $G = 1 << 30;

    expect(MachineDisks::clean([
        ['mount' => '/tank', 'used' => 1 * $G, 'total' => 101 * $G],
        ['mount' => '/tank/data', 'used' => 40 * $G, 'total' => 140 * $G],
        ['mount' => '/srv/data', 'used' => 40 * $G, 'total' => 140 * $G],
        ['mount' => '/backup', 'used' => 10 * $G, 'total' => 60 * $G],
        ['mount' => '/home', 'used' => 30 * $G, 'total' => 200 * $G],
        ['mount' => '/home/.snapshots', 'used' => 30 * $G, 'total' => 200 * $G],
        ['mount' => '/mnt/share', 'used' => 500 * $G, 'total' => 1000 * $G],
    ], ['disks' => [
        ['mount' => '/tank', 'device' => 'tank', 'fs_type' => 'zfs', 'total_bytes' => 101 * $G],
        ['mount' => '/tank/data', 'device' => 'tank/data', 'fs_type' => 'zfs', 'total_bytes' => 140 * $G],
        ['mount' => '/srv/data', 'device' => 'tank/data', 'fs_type' => 'zfs', 'total_bytes' => 140 * $G],
        ['mount' => '/backup', 'device' => 'backup', 'fs_type' => 'zfs', 'total_bytes' => 60 * $G],
        ['mount' => '/home', 'device' => '/dev/sda2', 'fs_type' => 'btrfs', 'total_bytes' => 200 * $G],
        ['mount' => '/home/.snapshots', 'device' => '/dev/sda2', 'fs_type' => 'btrfs', 'total_bytes' => 200 * $G],
        ['mount' => '/mnt/share', 'device' => 'nas:/export', 'fs_type' => 'nfs4', 'total_bytes' => 1000 * $G],
    ]]))->toBe([
        ['mount' => '/tank', 'used' => 41 * $G, 'total' => 141 * $G],
        ['mount' => '/backup', 'used' => 10 * $G, 'total' => 60 * $G],
        ['mount' => '/home', 'used' => 30 * $G, 'total' => 200 * $G],
    ]);
});
