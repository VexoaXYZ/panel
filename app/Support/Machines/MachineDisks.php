<?php

namespace App\Support\Machines;

/**
 * @phpstan-type Disk array{mount: string, used: int, total: int}
 * @phpstan-type DiskFact array{mount: string, device: string, fs_type: string, total_bytes: int}
 */
final class MachineDisks
{
    public const MAX = 8;

    /** Sizes from 1 EiB up come from FUSE and network mounts that report no real limit (df shows 16E). */
    public const ABSURD = 1 << 60;

    private const REMOTE = ['nfs', 'nfs4', 'cifs', 'smb3', 'smbfs', 'ceph', 'glusterfs'];

    private const PSEUDO = [
        'proc', 'sysfs', 'devtmpfs', 'devpts', 'tmpfs', 'cgroup', 'cgroup2', 'pstore', 'bpf', 'securityfs',
        'debugfs', 'tracefs', 'configfs', 'fusectl', 'mqueue', 'hugetlbfs', 'autofs', 'overlay', 'squashfs',
        'nsfs', 'binfmt_misc', 'rpc_pipefs', 'efivarfs', 'ramfs', 'fuse.lxcfs', 'fuse.portal', 'fuse.gvfsd-fuse',
    ];

    private const FILES = [
        '/etc/resolv.conf', '/etc/hostname', '/etc/hosts', '/etc/localtime', '/etc/timezone', '/etc/machine-id',
        '/etc/mtab', '/etc/passwd', '/etc/group', '/etc/shadow', '/etc/os-release', '/.dockerenv', '/run/.containerenv',
    ];

    private const FILE_EXTENSIONS = '/\.(conf|cnf|cfg|ini|json|ya?ml|toml|env|pem|crt|key|sock|log|txt|xml|properties|lock|pid)$/i';

    /**
     * One entry per filesystem. Mounts of the same device count once under the clearest mount, and the
     * datasets of one ZFS pool count as that pool: each dataset reports its own used bytes plus the pool's
     * shared free space, so the pool is the sum of their used bytes plus that free space, counted once.
     * Network and FUSE mounts are left out: they aren't this machine's disks, and some report sizes like 16 EiB.
     *
     * @param  array<mixed>  $disks
     * @return list<Disk>
     */
    public static function clean(array $disks, mixed $facts): array
    {
        $known = self::known($facts);
        $entries = [];
        foreach ($disks as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || ! is_numeric($disk['used'] ?? null) || ! is_numeric($disk['total'] ?? null)) {
                continue;
            }
            $entry = ['mount' => $disk['mount'], 'used' => (int) $disk['used'], 'total' => (int) $disk['total']];
            $fact = $known[$entry['mount']] ?? null;
            if ($entry['total'] < 1 << 30 || $entry['total'] >= self::ABSURD || self::skipped($entry['mount'], $fact['fs_type'] ?? null)) {
                continue;
            }
            $entries[] = [$entry, ($fact['device'] ?? '') !== '' ? $fact['device'] : null, $fact['fs_type'] ?? ''];
        }
        usort($entries, fn (array $a, array $b) => ($a[1] === null) <=> ($b[1] === null));

        /** @var array<string, array{mount: string, parts: array<string, array{0: int, 1: int}>}> $filesystems */
        $filesystems = [];
        $sizes = [];
        foreach ($entries as [$entry, $device, $fsType]) {
            $size = $entry['used'].':'.$entry['total'];
            [$key, $part] = $device === null ? ($sizes[$size] ?? ['size:'.$size, 'size:'.$size]) : [self::backing($device, $fsType), $device];
            $sizes[$size] ??= [$key, $part];

            if (! isset($filesystems[$key])) {
                $filesystems[$key] = ['mount' => $entry['mount'], 'parts' => []];
            } elseif (self::clearer($entry['mount'], $filesystems[$key]['mount'])) {
                $filesystems[$key]['mount'] = $entry['mount'];
            }
            $filesystems[$key]['parts'][$part] ??= [$entry['used'], max(0, $entry['total'] - $entry['used'])];
        }

        $picked = [];
        foreach ($filesystems as $filesystem) {
            $used = array_sum(array_column($filesystem['parts'], 0));
            $free = max([0, ...array_column($filesystem['parts'], 1)]);
            $picked[] = ['mount' => $filesystem['mount'], 'used' => $used, 'total' => $used + $free];
        }
        usort($picked, fn (array $a, array $b) => [$b['used'] / $b['total'], $a['mount']] <=> [$a['used'] / $a['total'], $b['mount']]);

        return array_slice($picked, 0, self::MAX);
    }

    /** @return list<DiskFact> */
    public static function facts(mixed $facts): array
    {
        $devices = [];
        foreach (self::known($facts) as $fact) {
            if ($fact['total_bytes'] >= self::ABSURD || self::skipped($fact['mount'], $fact['fs_type'])) {
                continue;
            }
            $device = $fact['device'] !== '' ? $fact['device'] : $fact['mount'];
            if (! isset($devices[$device]) || self::clearer($fact['mount'], $devices[$device]['mount'])) {
                $devices[$device] = $fact;
            }
        }

        return array_values($devices);
    }

    /** @param  list<Disk>  $disks */
    public static function fullest(array $disks): ?int
    {
        return $disks === [] ? null : max(array_map(fn (array $d) => (int) floor($d['used'] / $d['total'] * 100), $disks));
    }

    /** @return array<string, DiskFact> */
    private static function known(mixed $facts): array
    {
        $known = [];
        foreach (is_array($facts) && is_array($facts['disks'] ?? null) ? $facts['disks'] : [] as $disk) {
            if (is_array($disk) && is_string($disk['mount'] ?? null)) {
                $known[$disk['mount']] = [
                    'mount' => $disk['mount'],
                    'device' => is_string($disk['device'] ?? null) ? $disk['device'] : '',
                    'fs_type' => is_string($disk['fs_type'] ?? null) ? $disk['fs_type'] : '',
                    'total_bytes' => is_numeric($disk['total_bytes'] ?? null) ? (int) min((float) $disk['total_bytes'], (float) self::ABSURD) : 0,
                ];
            }
        }

        return $known;
    }

    private static function skipped(string $mount, ?string $fsType): bool
    {
        return in_array($fsType, self::PSEUDO, true)
            || in_array($fsType, self::REMOTE, true)
            || str_starts_with((string) $fsType, 'fuse.')
            || in_array($mount, self::FILES, true)
            || preg_match(self::FILE_EXTENSIONS, $mount) === 1
            || preg_match('#^/(snap|boot/efi|run|dev|sys|proc)(/|$)#', $mount) === 1;
    }

    /** What a mount's space comes from: its device, or for a ZFS dataset its pool (the name before the first slash). */
    private static function backing(string $device, string $fsType): string
    {
        return $fsType === 'zfs' ? 'zfs:'.strstr($device.'/', '/', true) : $device;
    }

    private static function clearer(string $mount, string $than): bool
    {
        if ($mount === '/' || $than === '/') {
            return $mount === '/' && $than !== '/';
        }

        return [strlen($mount), $mount] < [strlen($than), $than];
    }
}
