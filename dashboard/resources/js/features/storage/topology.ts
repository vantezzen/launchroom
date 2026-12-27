import type { TopologyLine } from '@/components/topology/topology';
import { stateWord } from './format';
import type { Host, Storage } from './format';

type Seen = App.Data.Storage.StorageServerData;

export type StorageLineKind =
    | 'connected'
    | 'waiting'
    | 'offline'
    | 'read_only'
    | 'lost'
    | 'conflict';

type Line = TopologyLine<StorageLineKind>;

/** How one server is connected to a storage. */
function lineOf(storage: Storage, seen: Seen, host: Host): Line {
    const line = (
        kind: StorageLineKind,
        label: string,
        state?: Line['state'],
    ): Line => ({
        key: `${host.id}-${storage.id}`,
        from: host.id,
        to: storage.id,
        kind,
        label,
        texts: state && [label],
        state,
    });

    if (storage.conflict.length > 0) {
        return line('conflict', 'On two servers', 'failed');
    }

    if (storage.status === 'failed') {
        return line('lost', 'Setup failed', 'failed');
    }

    if (storage.status === 'detached') {
        return line('waiting', 'Disconnected', 'idle');
    }

    if (seen.connectFailure !== null) {
        return line('lost', 'Couldn’t connect', 'failed');
    }

    // What it last reported is old; its node says that it is offline.
    if (!host.online) {
        return line('offline', `${host.name} is offline`);
    }

    const problem = stateWord(storage.type, seen.state);

    if (problem !== null) {
        return line(
            seen.state === 'read_only' ? 'read_only' : 'lost',
            problem,
            'failed',
        );
    }

    return seen.state === null || seen.connecting
        ? line('waiting', 'Connecting', 'progress')
        : line('connected', 'Connected');
}

/**
 * Which servers use which disks and network storage. Disks are listed by
 * their server and network storage by the middle of its servers, so lines
 * cross as little as possible.
 */
export function storageTopology(storages: Storage[], hosts: Host[]) {
    const lines = storages.flatMap((storage) => [
        ...storage.servers.flatMap((seen) => {
            const host = hosts.find((item) => item.id === seen.id);

            return host ? [lineOf(storage, seen, host)] : [];
        }),
        // Another server reports a disk only one may use.
        ...storage.conflict.flatMap((name): Line[] => {
            const host = hosts.find(
                (item) =>
                    item.name === name &&
                    !storage.servers.some((seen) => seen.id === item.id),
            );

            return host
                ? [
                      {
                          key: `${host.id}-${storage.id}`,
                          from: host.id,
                          to: storage.id,
                          kind: 'conflict',
                          label: 'On two servers',
                          texts: ['On two servers'],
                          state: 'failed',
                      },
                  ]
                : [];
        }),
    ]);
    const linked = (id: string) => lines.filter((line) => line.from === id);
    // Servers with more than their built-in disk first.
    const servers = [
        ...hosts.filter((host) => linked(host.id).length > 0),
        ...hosts.filter((host) => linked(host.id).length === 0),
    ];
    const middle = (storage: Storage) => {
        const at = lines
            .filter((line) => line.to === storage.id)
            .map((line) => servers.findIndex((host) => host.id === line.from));

        return at.length === 0
            ? servers.length
            : at.reduce((sum, i) => sum + i, 0) / at.length;
    };
    const connected = storages
        .filter((storage) => lines.some((line) => line.to === storage.id))
        .sort((a, b) => middle(a) - middle(b));

    return {
        servers,
        disks: connected.filter((storage) => storage.type !== 'network'),
        network: connected.filter((storage) => storage.type === 'network'),
        lines,
    };
}
