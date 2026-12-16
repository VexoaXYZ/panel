export type ImportSummary = {
    id: number;
    platform: string;
    source: 'api' | 'file';
    label: string;
    status: 'reading' | 'ready' | 'failed';
    error: string | null;
    errorField: string | null;
    version: string | null;
    machine: number | null;
    cleared: boolean;
    moving: boolean;
    readAt: string | null;
    switch: {
        state:
            | 'preparing'
            | 'adopting'
            | 'checking'
            | 'switching'
            | 'settling'
            | 'switched'
            | 'failed'
            | 'reverting'
            | 'reverted';
        note: string | null;
        at: string | null;
        // Stuck partway: Switch back, or Switch domains again, takes it over.
        stale: boolean;
        // Switched back, with apps still on Dokploy's network: Switch back again takes them off.
        joined: boolean;
        // Apps leaving Dokploy's network after a switch back: the page looks again until they have, or one fails.
        leaving: boolean;
        // Domains Dokploy's apps didn't answer for at the last switch back, which didn't go ahead.
        silent: string[];
    } | null;
    // Ports 80 and 443, from Dokploy's Traefik to ServerOS's proxy.
    handoff: {
        state:
            | 'checking'
            | 'freeing'
            | 'routing'
            | 'verifying'
            | 'handed'
            | 'failed'
            | 'restoring'
            | 'awaiting'
            | 'restored';
        note: string | null;
        at: string | null;
        // Stuck partway: Hand over ports, or Hand back, takes it over.
        stale: boolean;
        // Handed back, with apps that didn't get back on Dokploy's network: Hand back again puts them back.
        rejoin: boolean;
        // Handed back, with apps on their way back onto Dokploy's network.
        rejoining: boolean;
    } | null;
    createdAt: string | null;
};

export type ImportNote = {
    tone: 'bad' | 'input' | 'warn' | 'info';
    text: string;
};

export type ImportRow = {
    key: string;
    project: string;
    environment: string;
    name: string;
    kind: string;
    type: string;
    from: string | null;
    target: string;
    state: 'ready' | 'input' | 'skip';
    notes: ImportNote[];
    domains: string[];
    server: string | null;
};

export type ImportPreview = {
    rows: ImportRow[];
    counts: { ready: number; input: number; skip: number };
    projects: number;
    domains: number;
    databases: number;
    warnings: string[];
};

export type ImportData = {
    state: 'adopting' | 'copying' | 'copied' | 'failed' | 'skipped';
    note: string | null;
    at: string | null;
};

export type ImportMove = {
    state: 'deploying' | 'done' | 'failed';
    service: string | null;
    error: string | null;
    project: string | null;
    data: ImportData | null;
};

export type ImportSetup = {
    machines: { id: number; name: string; dokploy: boolean }[];
    imports: ImportSummary[];
};
