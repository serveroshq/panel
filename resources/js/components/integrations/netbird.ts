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
    linkedBy: 'joined' | 'address' | 'connection' | 'hostname' | null;
};

export type NetbirdChange = {
    id: number;
    kind: 'join' | 'leave';
    state: 'running' | 'done' | 'failed';
    step: string;
    manual: boolean;
    error: string | null;
    machine: { id: number; name: string };
};

export type NetbirdAccount = {
    peers: (NetbirdPeer & {
        machine: { id: number; name: string; href: string } | null;
    })[];
    machines: { id: number; name: string; provider: string | null }[];
    changes: NetbirdChange[];
    error: string | null;
};
