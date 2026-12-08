export type NetbirdPeer = {
    id: number;
    peerId: string;
    name: string;
    hostname: string;
    address: string | null;
    dnsLabel: string | null;
    os: string | null;
    version: string | null;
    online: boolean;
    lastSeen: string | null;
    linkedBy: 'address' | 'connection' | 'hostname' | null;
};

export type NetbirdAccount = {
    peers: (NetbirdPeer & {
        machine: { id: number; name: string; href: string } | null;
    })[];
    error: string | null;
};
