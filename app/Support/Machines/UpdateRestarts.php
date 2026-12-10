<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Models\MachinePolicy;

/**
 * Before updates: which services installing them may restart, and which of
 * those someone protected. The daemon finds them (`services` on each package
 * of a check); a daemon from before that sends none, and then nothing here
 * says or holds back anything.
 *
 * Whether an upgrade restarts a service is up to the package's install
 * scripts. A package that ships the service's unit file restarts it by
 * convention ("unit"); one that only ships the program it runs may ("program").
 * Holding back treats both as a restart.
 */
final class UpdateRestarts
{
    public const int MAX_PROTECTED = 50;

    /** Restarting these drops connections or stops what they run. */
    private const array DATABASES = ['postgresql', 'mysql', 'mysqld', 'mariadb', 'mongod', 'mongodb', 'redis', 'redis-server', 'valkey', 'valkey-server', 'memcached', 'clickhouse-server', 'elasticsearch', 'opensearch', 'cassandra', 'rabbitmq-server', 'etcd', 'influxdb'];

    private const array CONTAINERS = ['docker', 'containerd', 'podman', 'libvirtd', 'kubelet', 'k3s', 'k3s-agent', 'crio'];

    private const array SSH = ['ssh', 'sshd', 'openssh-server'];

    /**
     * A package's `services` from the daemon, checked, or null when it sent none.
     *
     * @return list<array{unit: string, running: bool, via: string}>|null
     */
    public static function fromPackage(mixed $services): ?array
    {
        if (! is_array($services)) {
            return null;
        }
        $out = [];
        foreach (array_slice($services, 0, 20) as $service) {
            if (! is_array($service) || ! is_string($service['unit'] ?? null) || preg_match(StaleServices::UNIT_PATTERN, $service['unit']) !== 1) {
                continue;
            }
            $out[$service['unit']] ??= [
                'unit' => $service['unit'],
                'running' => (bool) ($service['running'] ?? false),
                'via' => ($service['via'] ?? null) === 'unit' ? 'unit' : 'program',
            ];
        }

        return array_values($out);
    }

    /**
     * Every service these packages may restart, once each, running ones first.
     *
     * @param  iterable<array{name: string, services?: list<array{unit: string, running: bool, via: string}>|null}>  $packages
     * @return list<array{unit: string, running: bool, certain: bool, kind: string|null, packages: list<string>}>
     */
    public static function summarise(iterable $packages): array
    {
        $out = [];
        foreach ($packages as $package) {
            foreach ($package['services'] ?? [] as $service) {
                $unit = $service['unit'];
                $out[$unit] ??= ['unit' => $unit, 'running' => false, 'certain' => false, 'kind' => self::kind($unit), 'packages' => []];
                $out[$unit]['running'] = $out[$unit]['running'] || $service['running'];
                $out[$unit]['certain'] = $out[$unit]['certain'] || $service['via'] === 'unit';
                if (! in_array($package['name'], $out[$unit]['packages'], true)) {
                    $out[$unit]['packages'][] = $package['name'];
                }
            }
        }
        $out = array_values($out);
        usort($out, fn (array $a, array $b) => [$b['running'], $a['kind'] === null, $a['unit']] <=> [$a['running'], $b['kind'] === null, $b['unit']]);

        return $out;
    }

    /**
     * Whether any package says what it restarts: false for older daemons.
     *
     * @param  iterable<array{services?: list<array<string, mixed>>|null}>  $packages
     */
    public static function known(iterable $packages): bool
    {
        foreach ($packages as $package) {
            if (($package['services'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /** database, containers, ssh, or null for the rest. */
    public static function kind(string $unit): ?string
    {
        $base = preg_replace('/(@.*)?\.service$/', '', $unit) ?? $unit;

        return match (true) {
            in_array($base, self::CONTAINERS, true) => 'containers',
            in_array($base, self::SSH, true) => 'ssh',
            in_array($base, self::DATABASES, true) || (bool) preg_match('/^(postgresql|mysql|mariadb|mongod|redis)/', $base) => 'database',
            default => null,
        };
    }

    /**
     * The services this machine protects: its own list and its policy's.
     *
     * @return list<string>
     */
    public static function protected(Machine $machine, ?MachinePolicy $policy = null): array
    {
        $policy ??= MachinePolicies::for($machine);
        $units = array_values(array_unique([...($machine->protected_services ?? []), ...($policy->protected_services ?? [])]));
        sort($units);

        return $units;
    }

    /**
     * The packages an automatic install leaves out here, and the protected
     * services each may restart.
     *
     * @param  iterable<array{name: string, security: bool, services?: list<array{unit: string, running: bool, via: string}>|null}>  $packages
     * @param  list<string>  $protected
     * @return list<array{name: string, security: bool, units: list<string>}>
     */
    public static function heldBack(iterable $packages, array $protected): array
    {
        if ($protected === []) {
            return [];
        }
        $out = [];
        foreach ($packages as $package) {
            $units = array_values(array_filter(array_column($package['services'] ?? [], 'unit'), fn (string $unit) => self::matches($unit, $protected)));
            if ($units !== []) {
                $out[] = ['name' => $package['name'], 'security' => $package['security'], 'units' => $units];
            }
        }

        return $out;
    }

    /**
     * postgresql.service protects postgresql@16-main.service too: the
     * instances are the same database.
     *
     * @param  list<string>  $protected
     */
    public static function matches(string $unit, array $protected): bool
    {
        if (in_array($unit, $protected, true)) {
            return true;
        }
        $base = preg_replace('/@.*\.service$/', '.service', $unit);

        return $base !== $unit && in_array($base, $protected, true);
    }

    /**
     * "Held back: postgresql-16, because it may restart postgresql@16-main.service."
     *
     * @param  list<array{name: string, security: bool, units: list<string>}>  $held
     */
    public static function heldText(array $held): string
    {
        $parts = array_map(fn (array $h) => $h['name'].', because it may restart '.implode(' and ', $h['units']), array_slice($held, 0, 5));
        $more = count($held) - count($parts);

        return 'Held back: '.implode('; ', $parts).($more > 0 ? "; and {$more} more" : '').'.';
    }

    /**
     * A list of services as typed: one per line or comma, ".service" added.
     *
     * @return list<string>
     */
    public static function clean(mixed $given): array
    {
        $items = is_array($given) ? $given : preg_split('/[\s,]+/', (string) $given);
        $out = [];
        foreach ($items ?: [] as $item) {
            $unit = trim((string) $item);
            if ($unit === '') {
                continue;
            }
            if (! str_ends_with($unit, '.service')) {
                $unit .= '.service';
            }
            $out[$unit] = $unit;
        }
        $out = array_values($out);
        sort($out);

        return $out;
    }

    /** @return array<string, mixed> */
    public static function rules(string $key): array
    {
        return [
            $key => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_PROTECTED],
            $key.'.*' => ['string', 'max:256', 'regex:/^(?!-)[A-Za-z0-9@._:\\\\-]{1,248}(\.service)?$/'],
        ];
    }
}
