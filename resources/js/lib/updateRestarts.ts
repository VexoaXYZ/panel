/**
 * What installing updates may restart, from the services the daemon lists
 * on each waiting package. A daemon from before that lists none (null), and
 * then nothing is said, as before.
 */

export type UpdateService = {
    unit: string;
    running: boolean;
    /** unit: the package ships its unit file, so it restarts it. program: it may. */
    via: 'unit' | 'program';
};

export type RestartKind = 'database' | 'containers' | 'ssh' | null;

export type MayRestart = {
    unit: string;
    running: boolean;
    certain: boolean;
    kind: RestartKind;
    packages: string[];
};

export type HeldBack = { name: string; security: boolean; units: string[] };

/** An install planned for later that includes this machine. */
export type ScheduledInstall = {
    id: number;
    name: string;
    scheduledFor: string | null;
    machines: number;
    everything: boolean;
    packages: number;
    by: string | null;
};

type WithServices = {
    name: string;
    security?: boolean;
    services?: UpdateService[] | null;
};

const DATABASES = [
    'postgresql',
    'mysql',
    'mysqld',
    'mariadb',
    'mongod',
    'mongodb',
    'redis',
    'redis-server',
    'valkey',
    'valkey-server',
    'memcached',
    'clickhouse-server',
    'elasticsearch',
    'opensearch',
    'cassandra',
    'rabbitmq-server',
    'etcd',
    'influxdb',
];
const CONTAINERS = [
    'docker',
    'containerd',
    'podman',
    'libvirtd',
    'kubelet',
    'k3s',
    'k3s-agent',
    'crio',
];
const SSH = ['ssh', 'sshd', 'openssh-server'];

export function restartKind(unit: string): RestartKind {
    const base = unit.replace(/(@.*)?\.service$/, '');
    if (CONTAINERS.includes(base)) return 'containers';
    if (SSH.includes(base)) return 'ssh';
    if (
        DATABASES.includes(base) ||
        /^(postgresql|mysql|mariadb|mongod|redis)/.test(base)
    )
        return 'database';
    return null;
}

export function restartsKnown(packages: WithServices[]): boolean {
    return packages.some((p) => p.services != null);
}

/** Every service these packages may restart, once each, running ones first. */
export function mayRestart(packages: WithServices[]): MayRestart[] {
    const out = new Map<string, MayRestart>();
    for (const p of packages) {
        for (const s of p.services ?? []) {
            const entry = out.get(s.unit) ?? {
                unit: s.unit,
                running: false,
                certain: false,
                kind: restartKind(s.unit),
                packages: [],
            };
            entry.running ||= s.running;
            entry.certain ||= s.via === 'unit';
            if (!entry.packages.includes(p.name)) entry.packages.push(p.name);
            out.set(s.unit, entry);
        }
    }
    return [...out.values()].sort(
        (a, b) =>
            Number(b.running) - Number(a.running) ||
            Number(a.kind === null) - Number(b.kind === null) ||
            a.unit.localeCompare(b.unit),
    );
}

/** postgresql.service protects postgresql@16-main.service too. */
export function isProtected(unit: string, protectedUnits: string[]): boolean {
    if (protectedUnits.includes(unit)) return true;
    const base = unit.replace(/@.*\.service$/, '.service');
    return base !== unit && protectedUnits.includes(base);
}

export function heldBack(
    packages: WithServices[],
    protectedUnits: string[],
): HeldBack[] {
    if (!protectedUnits.length) return [];
    return packages
        .map((p) => ({
            name: p.name,
            security: !!p.security,
            units: (p.services ?? [])
                .map((s) => s.unit)
                .filter((u) => isProtected(u, protectedUnits)),
        }))
        .filter((h) => h.units.length > 0);
}

/** "a", "a and b", "a, b and c". */
export function listUnits(units: string[], and: string): string {
    if (units.length <= 1) return units.join('');
    return `${units.slice(0, -1).join(', ')} ${and} ${units[units.length - 1]}`;
}
