import { Link } from '@inertiajs/react';
import { DeviceImage } from '@/components/devices/device-image';
import { serverStatus, Status } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { nodeFrame, Topology } from '@/components/topology/topology';
import type { LineStyle, TopologyNode } from '@/components/topology/topology';
import { deviceKind, deviceStatus } from '@/features/servers/format';
import { formatBytes, plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { storageLed, storageStatus, TYPE_LABEL } from './format';
import type { Host, Storage } from './format';
import { SpaceBar } from './space-bar';
import { storageTopology } from './topology';
import type { StorageLineKind } from './topology';

const styles: Record<StorageLineKind, LineStyle> = {
    connected: { stroke: 'var(--foreground)', label: 'Connected' },
    waiting: {
        stroke: 'var(--muted-foreground)',
        dash: '1 4',
        label: 'Connecting or disconnected',
    },
    offline: {
        stroke: 'var(--muted-foreground)',
        dash: '1 4',
        label: 'Server offline',
    },
    read_only: {
        stroke: 'var(--status-error)',
        dash: '10 4',
        label: 'Read-only',
    },
    lost: {
        stroke: 'var(--status-error)',
        dash: '4 4',
        label: 'Not connected',
    },
    conflict: {
        stroke: 'var(--status-error)',
        label: 'Same disk on two servers',
    },
};

const SERVER_H = 124;
const STORAGE_H = 104;
const LINK =
    'outline-none focus-visible:ring-2 focus-visible:ring-signal focus-visible:ring-inset';

/**
 * Which servers use which disks and network storage (Storage page). A
 * server's built-in disk is part of its node. Attached disks are on the
 * left of the servers and network storage on the right, so the lines of a
 * shared one don't cross those of the disks. Not shown while no server has
 * more than its built-in disk.
 */
export function StorageTopology({
    storages,
    hosts,
}: {
    storages: Storage[];
    hosts: Host[];
}) {
    const { servers, disks, network, lines } = storageTopology(storages, hosts);

    if (lines.length === 0) {
        return null;
    }

    const serverNode = (host: Host): TopologyNode => ({
        id: host.id,
        name: host.name,
        height: SERVER_H,
        content: <ServerNode host={host} />,
    });
    const storageNode = (storage: Storage): TopologyNode => ({
        id: storage.id,
        name: storage.name,
        height: STORAGE_H,
        content: <StorageNode storage={storage} />,
    });
    // With one kind of storage the servers come first.
    const columns =
        disks.length > 0 && network.length > 0
            ? [
                  disks.map(storageNode),
                  servers.map(serverNode),
                  network.map(storageNode),
              ]
            : [
                  servers.map(serverNode),
                  [...disks, ...network].map(storageNode),
              ];

    return (
        <Topology
            title="Storage topology"
            columns={columns}
            main={columns.length === 3 ? 1 : 0}
            stack={[
                ...servers.map((host) => [
                    serverNode(host),
                    ...disks
                        .filter(
                            (disk) =>
                                lines.find((line) => line.to === disk.id)
                                    ?.from === host.id,
                        )
                        .map(storageNode),
                ]),
                network.map(storageNode),
            ].filter((group) => group.length > 0)}
            lanes
            lines={lines}
            styles={styles}
            legend={lines.some((line) => line.kind !== 'connected')}
        />
    );
}

function ServerNode({ host }: { host: Host }) {
    const { state, label } = serverStatus[host.status];

    return (
        <div className={cn(nodeFrame, 'flex flex-col overflow-hidden')}>
            <Link
                href={host.serverHref}
                aria-label={`${host.name}, ${label}`}
                className={cn(
                    'flex min-h-0 flex-1 items-center gap-3 px-3 hover:bg-hover',
                    LINK,
                )}
            >
                <DeviceImage
                    device={deviceKind(host)}
                    status={deviceStatus(host.status)}
                    size={64}
                    className="shrink-0"
                />
                <span className="flex min-w-0 flex-col gap-0.5">
                    <span className="truncate type-label" title={host.name}>
                        {host.name}
                    </span>
                    {!host.online && (
                        <Status
                            state={state}
                            label={label}
                            className="type-small"
                        />
                    )}
                </span>
            </Link>
            <Link
                href={host.href}
                className={cn(
                    'flex flex-col gap-1.5 border-t px-3 pt-2 pb-3 hover:bg-hover',
                    LINK,
                )}
            >
                <span className="flex items-baseline justify-between gap-2 type-small">
                    <span className="truncate">{TYPE_LABEL.own}</span>
                    <Free bytes={host.freeBytes} />
                </span>
                <SpaceBar
                    total={host.totalBytes}
                    free={host.freeBytes}
                    services={0}
                    copies={0}
                    plain
                />
            </Link>
        </div>
    );
}

function StorageNode({ storage }: { storage: Storage }) {
    const { state, label } = storageStatus(storage);
    return (
        <Link
            href={storage.href}
            aria-label={`${storage.name}, ${TYPE_LABEL[storage.type]}, ${label}`}
            className={cn(
                nodeFrame,
                'flex items-center gap-3 px-3 hover:border-border-strong',
                LINK,
            )}
        >
            {/* The drive fills a third of its canvas, the NAS half of it. */}
            <span className="flex w-16 shrink-0 justify-center">
                <StorageImage
                    type={storage.type}
                    status={storageLed(storage)}
                    size={storage.type === 'network' ? 104 : 116}
                />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                <span className="truncate type-label" title={storage.name}>
                    {storage.name}
                </span>
                <span className="flex min-w-0 items-baseline justify-between gap-2 type-small text-muted-foreground">
                    {state === 'active' ? (
                        <>
                            <span className="truncate">
                                {storage.services.length > 0
                                    ? plural(storage.services.length, 'service')
                                    : 'No services'}
                            </span>
                            <Free bytes={storage.freeBytes} />
                        </>
                    ) : (
                        <Status
                            state={state}
                            label={label}
                            className="type-small"
                        />
                    )}
                </span>
                <SpaceBar
                    total={storage.totalBytes}
                    free={storage.freeBytes}
                    services={0}
                    copies={0}
                    plain
                />
            </span>
        </Link>
    );
}

function Free({ bytes }: { bytes: number | null }) {
    return (
        <span className="shrink-0 text-muted-foreground tabular-nums">
            {bytes === null ? 'Not measured' : `${formatBytes(bytes)} free`}
        </span>
    );
}
