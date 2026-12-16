export type PendingUpdate = {
    name: string;
    from: string | null;
    to: string | null;
    security: boolean;
    archs?: string[];
};

/**
 * One entry per package name, security first. A multiarch machine lists a
 * package once per architecture; the name is what gets installed, so the
 * name is the row and the selection key.
 */
export function uniqueUpdates<T extends PendingUpdate>(packages: T[]): T[] {
    const byName = new Map<string, T>();
    for (const pkg of packages) {
        const seen = byName.get(pkg.name);
        if (!seen) {
            byName.set(pkg.name, { ...pkg, archs: [...(pkg.archs ?? [])] });
            continue;
        }
        seen.security = seen.security || pkg.security;
        for (const arch of pkg.archs ?? []) {
            if (!seen.archs!.includes(arch)) seen.archs!.push(arch);
        }
    }

    return [...byName.values()].sort(
        (a, b) => Number(b.security) - Number(a.security),
    );
}

/** The selection with one name ticked or unticked, every other pick kept. */
export function toggle(
    selected: string[],
    name: string,
    on: boolean,
): string[] {
    const rest = selected.filter((n) => n !== name);

    return on ? [...rest, name] : rest;
}

/** Whether every listed update is picked. */
export function allPicked(
    selected: string[],
    packages: PendingUpdate[],
): boolean {
    const picked = new Set(selected);

    return packages.length > 0 && packages.every((pkg) => picked.has(pkg.name));
}
