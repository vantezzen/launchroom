import type { ReactNode } from 'react';
import { StorageImage } from '@/components/storage/storage-image';
import { PickDisk, UseDisk } from '@/features/storage/add-storage';
import { ConnectNetworkView } from '@/features/storage/connect-network';
import type {
    NetworkForm,
    NetworkSetup,
} from '@/features/storage/connect-network';
import { NetworkSection } from '@/features/storage/network-section';
import { MoveStorageForm } from '@/features/storage/move-dialog';
import { StorageMovePanel } from '@/features/storage/move-panel';
import { ServerStorages } from '@/features/storage/server-storages';
import {
    BuiltInDiskCard,
    FoundDiskCard,
    StorageCard,
} from '@/features/storage/storage-card';
import { StorageOptions } from '@/features/storage/storage-picker';
import { DiskGrowthStates } from './disk-growth-states';
import { HandoverStates } from './handover-states';
import { StorageStep } from '@/features/storage/storage-step';
import { SuggestionStates } from './suggestion-states';
import { TopologyStates } from './topology-states';
import { RestorePlaceView } from '@/features/backups/restore-place';
import { VolumeDoubts } from '@/features/recovery/volume-doubts';

/**
 * D170: Storage. The pictures, the cards in every state, adding a disk, the
 * picker for a new service, the move dialog and the move in each phase.
 * Sample data; nothing posts unless a button is clicked.
 */

export const title = 'Storage: disks, network storage and moves';

const GB = 1024 ** 3;
const ago = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

type Storage = App.Data.Storage.StorageData;
type Move = App.Data.Storage.StorageMoveData;
type Host = App.Data.Storage.StorageHostData;
type Found = App.Data.Storage.FoundDiskData;
type Target = App.Data.Storage.StorageTargetData;

const service = (
    name: string,
    logo: string,
    gb: number,
): App.Data.Storage.StorageServiceData => ({
    instanceId: `ins_${name}`,
    name,
    detail: 'shop, production',
    logo,
    bytes: gb * GB,
    href: '#',
    server: 'server-1',
});

const seen = (
    name: string,
    state: App.Enums.Storage.StorageState | null = 'ready',
    problem: string | null = null,
): App.Data.Storage.StorageServerData => ({
    id: `srv_${name}`,
    name,
    href: '#',
    state,
    since: ago(35),
    mountPoint: '/mnt/data',
    inUse: true,
    problem,
    hint: null,
    address: null,
    connecting: false,
    connectFailure: null,
    asksPublic: false,
    mounts: false,
    firewallOff: false,
    publicIp: null,
});

const speed = (
    rating: App.Enums.Storage.StorageSpeedRating,
): App.Data.Storage.StorageTestData => ({
    rating,
    writeMbps: 880,
    readMbps: 1240,
    readIops: 14200,
    fsyncMs: 1.8,
    testedAt: ago(90),
    server: 'server-1',
});

const base: Storage = {
    id: 'sto_01J9Z8X7W6V5T4S3R2Q1P0N9MK',
    name: 'data-disk',
    type: 'disk',
    status: 'ready',
    filesystem: 'ext4',
    model: 'Hetzner Volume',
    source: null,
    servers: [seen('server-1')],
    totalBytes: 500 * GB,
    freeBytes: 312 * GB,
    usedByServicesBytes: 151 * GB,
    oldCopiesBytes: 24 * GB,
    oldCopies: 1,
    services: [
        service('postgres', 'postgres', 118),
        service('analytics', 'clickhouse', 33),
    ],
    speed: speed('fast'),
    testing: false,
    conflict: [],
    canConfirmShared: false,
    shared: false,
    failure: null,
    forecast: null,
    href: '#storage',
    address: null,
    failureReason: null,
    buckets: true,
    locks: true,
};

const storages: Storage[] = [
    base,
    {
        ...base,
        id: 'sto_nas',
        name: 'office-nas',
        type: 'network',
        filesystem: 'nfs4',
        model: null,
        source: '10.0.0.4:/export/apps',
        servers: [seen('server-1'), seen('server-2')],
        totalBytes: 8000 * GB,
        freeBytes: 5100 * GB,
        usedByServicesBytes: 640 * GB,
        oldCopiesBytes: 0,
        services: [
            service('uploads', 's3', 420),
            service('media', 'nextcloud', 180),
            service('archive', 'docker', 40),
        ],
        speed: speed('slow'),
        shared: true,
    },
    {
        ...base,
        id: 'sto_filling',
        name: 'postgres-disk',
        freeBytes: 71 * GB,
        usedByServicesBytes: 410 * GB,
        oldCopiesBytes: 0,
        services: [service('postgres', 'postgres', 410)],
        speed: speed('fine'),
        forecast: { perDayMb: 6144, freeMb: 72704, daysLeft: 12 },
    },
    {
        ...base,
        id: 'sto_full',
        name: 'logs-disk',
        freeBytes: 18 * GB,
        usedByServicesBytes: 460 * GB,
        oldCopiesBytes: 0,
        speed: null,
    },
    {
        ...base,
        id: 'sto_setup',
        name: 'new-disk',
        status: 'setting_up',
        servers: [seen('server-1', null)],
        totalBytes: null,
        freeBytes: null,
        usedByServicesBytes: 0,
        oldCopiesBytes: 0,
        services: [],
        speed: null,
    },
    {
        ...base,
        id: 'sto_missing',
        name: 'backup-disk',
        servers: [
            seen(
                'server-1',
                'missing',
                'backup-disk isn’t connected to server-1',
            ),
        ],
    },
    {
        ...base,
        id: 'sto_conflict',
        name: 'shared-disk',
        servers: [seen('server-1'), seen('server-2')],
        conflict: ['server-1', 'server-2'],
        services: [],
    },
    {
        ...base,
        id: 'sto_failed',
        name: 'broken-disk',
        status: 'failed',
        failure:
            'The disk isn’t blank, so launchroom didn’t format it. Empty it on the server first if you don’t need what is on it.',
        servers: [seen('server-2', null)],
        services: [],
        speed: null,
    },
    {
        ...base,
        id: 'sto_detached',
        name: 'old-disk',
        status: 'detached',
        servers: [{ ...seen('server-1', null), inUse: false }],
        services: [],
    },
];

const device = (kind: App.Enums.DeviceKind): App.Data.Servers.DeviceData => ({
    kind,
    detected: kind,
    overridden: false,
    model: null,
    provider: null,
    providerName: null,
    virtualized: false,
});

const blank: Found = {
    ref: { kind: 'disk', device: '8:16', uuid: null, mountPoint: null },
    name: 'sdb',
    type: 'disk',
    bytes: 250 * GB,
    model: 'Hetzner Volume',
    serial: '104218736',
    label: null,
    source: null,
    filesystem: null,
    mountPoint: null,
    action: 'format',
    reason: null,
    askTemporary: true,
    network: false,
    suggestedName: 'data-disk',
    storage: null,
    storageName: null,
    from: null,
    services: 0,
    asksOff: false,
    move: null,
};

const unmounted: Found = {
    ...blank,
    ref: {
        kind: 'disk',
        device: '8:32',
        uuid: '5f2c1f0a-8c9b-4c1b-9d3e-0a1b2c3d4e5f',
        mountPoint: null,
    },
    name: 'sdc',
    model: 'Samsung T7',
    serial: 'S5TENJ0R',
    label: 'photos',
    bytes: 2000 * GB,
    filesystem: 'ext4',
    action: 'create',
    askTemporary: false,
    suggestedName: 'photos',
};

const share: Found = {
    ...blank,
    ref: { kind: 'mount', device: null, uuid: null, mountPoint: '/mnt/nas' },
    name: '/mnt/nas',
    type: 'network',
    bytes: 8000 * GB,
    model: null,
    serial: null,
    source: '10.0.0.4:/export/apps',
    filesystem: 'nfs4',
    mountPoint: '/mnt/nas',
    action: 'create',
    askTemporary: false,
    network: true,
    suggestedName: 'nas',
};

const blocked: Found = {
    ...blank,
    ref: { ...blank.ref, device: '8:0' },
    name: 'sda',
    model: 'Samsung SSD 870',
    bytes: 1000 * GB,
    action: null,
    reason: 'In use: it has partitions, RAID, LVM or swap on it',
};

const host = (
    name: string,
    kind: App.Enums.DeviceKind,
    overrides: Partial<Host> = {},
): Host => ({
    id: `srv_${name}`,
    name,
    device: device(kind),
    href: '#',
    serverHref: '#',
    status: 'online',
    forecast: null,
    online: true,
    unavailable: null,
    totalBytes: 160 * GB,
    freeBytes: 92 * GB,
    speed: speed('fine'),
    services: [service('shop', 'laravel', 12)],
    copies: [],
    found: [],
    measuredAt: ago(1),
    networkUnavailable: null,
    firewallOff: false,
    ...overrides,
});

const hosts: Host[] = [
    host('server-1', 'cloud', { found: [blank, unmounted, share, blocked] }),
    host('home-nuc', 'minipc'),
    host('macbook', 'laptop', {
        unavailable: 'Storage isn’t available with rootless Docker or on a Mac',
        services: [],
        speed: null,
    }),
];

const target = (storage: Storage, overrides: Partial<Target> = {}): Target => ({
    place: {
        key: storage.id,
        name: storage.name,
        type: storage.type,
        totalBytes: storage.totalBytes,
        freeBytes: storage.freeBytes,
        freeAfterBytes:
            storage.freeBytes === null ? null : storage.freeBytes - 58 * GB,
        speed: storage.speed?.rating ?? null,
        state: 'ready',
        conflict: false,
        filesystem: storage.filesystem,
        attributes: true,
        locks: true,
        open: false,
    },
    suggested: false,
    recommended: false,
    current: false,
    refusal: null,
    warnings: [],
    needsConfirmation: false,
    ...overrides,
});

const targets: Target[] = [
    target(storages[0], { suggested: true, recommended: true }),
    target(storages[1], {
        warnings: [
            'Slow for databases. Queries that read or write a lot will take longer.',
            'Databases on network storage are slower, and they stop working while the network is away. An attached disk is the better place.',
        ],
        needsConfirmation: true,
    }),
    target(storages[3], {
        refusal: 'Needs 58 GB, 18 GB free. Free up space or add a disk.',
    }),
];

const plan: App.Data.Storage.ServiceStoragePlanData = {
    instanceId: 'ins_postgres',
    service: 'postgres',
    kind: 'database',
    server: 'server-1',
    device: device('cloud'),
    data: [
        {
            id: 'vol_1',
            mountPath: '/var/lib/postgresql/data',
            bytes: 58 * GB,
            key: 'own',
            place: 'server-1’s built-in disk',
            type: 'own',
        },
    ],
    targets,
    blocked: null,
    copySeconds: 620,
    downtimeSeconds: 51,
    longestDowntimeSeconds: 640,
    asksAfterSeconds: 120,
    heldServices: ['shop', 'worker'],
    canAddStorage: true,
};

const move = (status: Move['status'], overrides: Partial<Move> = {}): Move => ({
    id: `stm_${status}`,
    instanceId: 'ins_postgres',
    service: 'postgres',
    href: '#',
    status,
    server: 'server-1',
    device: device('cloud'),
    from: 'server-1’s built-in disk',
    fromType: 'own',
    to: 'data-disk',
    toType: 'disk',
    volumes: [
        {
            name: '/var/lib/postgresql/data',
            from: 'server-1’s built-in disk',
            bytes: 58 * GB,
            copiedBytes: 24.6 * GB,
            totalBytes: 58 * GB,
            done: false,
        },
    ],
    percent: null,
    cancelling: false,
    message: null,
    startedAt: ago(6),
    stoppedAt: null,
    finishedAt: null,
    downtimeSeconds: null,
    estimatedDowntimeSeconds: null,
    changedBytes: null,
    copies: [],
    canCancel: false,
    canConfirm: false,
    canGoBack: false,
    lost: null,
    toId: null,
    ...overrides,
});

const moves: Move[] = [
    move('copying', { percent: 42, canCancel: true }),
    move('waiting', {
        estimatedDowntimeSeconds: 372,
        changedBytes: 31.4 * GB,
        canCancel: true,
        canConfirm: true,
    }),
    move('stopping', { estimatedDowntimeSeconds: 41, canCancel: true }),
    move('finishing', {
        percent: 71,
        volumes: [
            {
                name: '/var/lib/postgresql/data',
                from: 'server-1’s built-in disk',
                bytes: 58 * GB,
                copiedBytes: 0.71 * GB,
                totalBytes: GB,
                done: false,
            },
        ],
        canCancel: true,
    }),
    move('switching'),
    move('unhealthy', { canGoBack: true }),
    move('going_back'),
    move('reverting', { cancelling: true }),
    move('succeeded', {
        downtimeSeconds: 47,
        copies: [
            {
                id: 'vcp_1',
                label: 'postgres in shop',
                bytes: 58 * GB,
                reason: 'moved',
                status: 'kept',
                createdAt: ago(9),
                place: 'server-1’s built-in disk',
                message: null,
                needed: false,
                lost: null,
            },
        ],
    }),
    move('succeeded', {
        id: 'stm_lost',
        lost: 'data-disk isn’t connected to server-1',
        toId: storages[0].id,
        copies: [
            {
                id: 'vcp_2',
                label: 'postgres in shop',
                bytes: 58 * GB,
                reason: 'moved',
                status: 'kept',
                createdAt: ago(9),
                place: 'server-1’s built-in disk',
                message: null,
                needed: false,
                lost: 'data-disk isn’t connected to server-1',
            },
        ],
    }),
    move('failed', {
        message: 'data-disk ran out of space while the data was copied.',
    }),
    move('failed', {
        id: 'stm_differs',
        message:
            'data-disk didn’t keep the data as it was written, so nothing was switched. Check data-disk for errors before you use it again.',
    }),
    move('rolled_back'),
];

const stepService = (
    name: string,
    logo: string,
    gb: number,
    place: string | null,
    overrides: Partial<App.Data.Storage.StorageStepServiceData> = {},
): App.Data.Storage.StorageStepServiceData => ({
    id: `ins_${name}`,
    name: `${name} (shop / production)`,
    logo,
    volumes: [`vol_${name}`],
    bytes: gb * GB,
    empty: false,
    place,
    refusal: null,
    ...overrides,
});

const newOwn: App.Data.Storage.StoragePlaceData = {
    ...targets[0].place,
    key: 'own',
    name: 'server-2’s built-in disk',
    type: 'own',
    totalBytes: 160 * GB,
    freeBytes: 92 * GB,
    freeAfterBytes: 80 * GB,
    speed: 'fine',
};

const step: App.Data.Storage.StorageStepData = {
    shown: true,
    server: 'server-2',
    device: device('cloud'),
    from: device('minipc'),
    rows: [
        {
            key: storages[0].id,
            name: 'data-disk',
            type: 'disk',
            canBring: true,
            services: [
                stepService('postgres', 'postgres', 118, storages[1].id),
                stepService('uploads', 's3', 33, 'later'),
            ],
        },
        {
            key: 'own',
            name: 'server-1’s built-in disk',
            type: 'own',
            canBring: false,
            services: [stepService('redis', 'redis', 12, 'own')],
        },
    ],
    places: [
        newOwn,
        {
            ...targets[0].place,
            key: storages[1].id,
            name: 'cabinet',
            totalBytes: 1000 * GB,
            freeBytes: 730 * GB,
            freeAfterBytes: 612 * GB,
        },
    ],
    ok: true,
    warnings: ['The size of postgres is an estimate from its backup.'],
    needsConfirmation: true,
    canLeaveOut: true,
    canAddStorage: true,
    offWarning: null,
};

const fullStep: App.Data.Storage.StorageStepData = {
    ...step,
    rows: [
        {
            ...step.rows[0],
            services: [
                stepService('postgres', 'postgres', 118, 'own', {
                    refusal:
                        'Needs 142 GB, 92 GB free. Free up space or add a disk.',
                }),
            ],
        },
    ],
    places: [{ ...newOwn, freeAfterBytes: 0 }],
    ok: false,
    warnings: [],
    needsConfirmation: false,
};

const restorePlan: App.Data.Backups.RestorePlanData = {
    bytes: 58 * GB,
    estimatedFromBytes: null,
    server: 'server-1',
    device: device('cloud'),
    places: targets.map((item, index) => ({
        id: index === 1 ? 'own' : item.place.key,
        server: 'server-1',
        target:
            index === 1
                ? {
                      ...item,
                      warnings: [],
                      needsConfirmation: false,
                      place: { ...newOwn, name: 'server-1’s built-in disk' },
                  }
                : { ...item, suggested: false },
    })),
    suggested: storages[0].id,
    current: storages[0].id,
    anyServer: false,
    lost: null,
    refusal: null,
    warnings: [],
    needsConfirmation: false,
    canAddStorage: true,
};

const doubt: App.Data.Instance.VolumeDoubtData = {
    volume: 'vol_1',
    name: 'postgres (shop / production)',
    logo: 'postgres',
    mountPath: '/var/lib/postgresql/data',
    places: [
        {
            id: null,
            name: 'server-1’s built-in disk',
            server: 'server-1',
            type: 'own',
            device: device('cloud'),
            bytes: 41 * GB,
            lastChangedAt: null,
        },
        {
            id: 'vdt_1',
            name: 'data-disk',
            server: 'server-1',
            type: 'disk',
            device: null,
            bytes: 58 * GB,
            lastChangedAt: new Date(Date.now() - 2 * 3_600_000).toISOString(),
        },
    ],
};

const nothing = () => undefined;

const bringStep: App.Data.Storage.StorageStepData = {
    ...step,
    rows: step.rows.map((row) =>
        row.canBring
            ? {
                  ...row,
                  services: row.services.map((service) => ({
                      ...service,
                      place: 'bring',
                  })),
              }
            : row,
    ),
    needsConfirmation: false,
    offWarning:
        'If server-1 is still running with this disk, both servers write to it and the data is destroyed.',
};

const known: Found = {
    ...blank,
    action: 'take_over',
    filesystem: 'ext4',
    askTemporary: false,
    storage: storages[0].id,
    storageName: 'data-disk',
    from: 'server-1',
    services: 5,
};

const mounted = (
    name: string,
    overrides: Partial<App.Data.Storage.StorageServerData> = {},
): App.Data.Storage.StorageServerData => ({
    ...seen(name),
    mountPoint: null,
    mounts: true,
    address: '192.168.1.20',
    ...overrides,
});

const nas: Storage = {
    ...storages[1],
    id: 'sto_nfs',
    address: {
        host: 'nas.example.com',
        port: 2049,
        path: '/volume1/apps',
        version: '4.2',
    },
    servers: [
        mounted('server-1'),
        mounted('server-2'),
        mounted('home-nuc', {
            state: null,
            address: null,
            connectFailure: 'denied',
            problem:
                'nas.example.com refuses home-nuc. Allow the address of home-nuc for this folder in the settings of your network storage.',
        }),
    ],
};

const page = (
    storage: Storage,
    overrides: Partial<App.Data.Storage.StorageShowPageData> = {},
): App.Data.Storage.StorageShowPageData => ({
    teamId: 'team_1',
    storage,
    copies: [],
    unknownFolders: [],
    moves: [],
    handover: null,
    canMoveServer: false,
    takeovers: [],
    retired: [],
    can: { manage: true, move: true },
    addedAt: ago(9000),
    measuredAt: ago(2),
    serial: null,
    uuid: null,
    removeBlocked: null,
    testFailed: false,
    addressChange: null,
    connectable: [
        { id: 'srv_4', name: 'fsn-4', reason: null },
        {
            id: 'srv_5',
            name: 'fsn-5',
            reason: 'Update fsn-5 to use network storage',
        },
    ],
    ...overrides,
});

const change: App.Data.Storage.StorageAddressChangeData = {
    status: 'stopping',
    to: { ...nas.address!, host: '192.168.1.99' },
    server: 'server-1',
    since: ago(4),
    waitsFor: ['uploads', 'media'],
    slow: true,
    failure: null,
    asksPublic: false,
    foundAddress: null,
    publicIp: null,
    firewallOff: false,
};

const networkForm: NetworkForm = {
    name: 'office-nas',
    server: 'srv_server-1',
    host: 'nas.example.com',
    path: '/volume1/apps',
    port: '2049',
    version: '4.2',
};

const setup: NetworkSetup = {
    id: 'sto_new',
    status: 'failed',
    href: '#',
    reason: 'denied',
    message:
        'nas.example.com refuses server-1. Allow the address of server-1 for this folder in the settings of your network storage.',
    address: null,
    publicIp: null,
    firewallOff: false,
    joinId: null,
    joinName: null,
    canAdopt: false,
};

const setups: [string, string, NetworkSetup | null][] = [
    ['network-form', 'Network storage: the form', null],
    ['network-refused', 'Network storage: refused', setup],
    [
        'network-checking',
        'Network storage: the server looks',
        { ...setup, status: 'setting_up', reason: null, message: null },
    ],
    [
        'network-public',
        'Network storage: a public address',
        {
            ...setup,
            reason: 'public',
            message: null,
            address: '203.0.113.50',
            publicIp: '203.0.113.7',
        },
    ],
    [
        'network-join',
        'Network storage: a storage of the team',
        {
            ...setup,
            reason: 'marker_exists',
            joinId: 'sto_nfs',
            joinName: 'office-nas',
        },
    ],
];

function Block({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{name}</p>
            {children}
        </div>
    );
}

export default function StorageStates() {
    return (
        <div className="flex min-w-0 flex-col gap-12">
            <Block name="Pictures">
                <div className="flex flex-wrap items-end gap-2 rounded-xl border bg-recessed p-4">
                    <StorageImage type="own" server="cloud" size={176} />
                    <StorageImage type="disk" size={176} />
                    <StorageImage type="network" size={176} />
                    <StorageImage type="disk" status="busy" size={176} />
                    <StorageImage type="disk" status="unreachable" size={176} />
                    <StorageImage type="disk" status="offline" size={176} />
                    <StorageImage type="disk" outline size={176} />
                    <StorageImage type="disk" size={64} />
                </div>
            </Block>
            <Block name="Cards">
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {storages.map((storage) => (
                        <StorageCard key={storage.id} storage={storage} />
                    ))}
                    {hosts.map((item) => (
                        <BuiltInDiskCard key={item.id} host={item} />
                    ))}
                    <FoundDiskCard
                        disk={blank}
                        server="server-1"
                        onUse={() => undefined}
                    />
                    <FoundDiskCard
                        disk={{ ...share, action: 'adopt' }}
                        server="server-1"
                        onUse={() => undefined}
                    />
                </div>
            </Block>
            <TopologyStates
                base={base}
                host={(name, extra) => host(name, 'cloud', extra)}
                seen={seen}
                block={Block}
            />
            <div className="grid items-start gap-6 lg:grid-cols-2">
                {setups.map(([id, name, state]) => (
                    <Block key={id} name={name}>
                        <div id={id} className="rounded-2xl border bg-card p-6">
                            <ConnectNetworkView
                                servers={hosts}
                                form={networkForm}
                                setup={state}
                                sending={false}
                                errors={{}}
                                onChange={nothing}
                                onSubmit={nothing}
                                onAdopt={nothing}
                                onConfirm={nothing}
                                onJoin={nothing}
                                onEdit={nothing}
                            />
                        </div>
                    </Block>
                ))}
            </div>
            <SuggestionStates />
            <Block name="Growth and prediction">
                <div id="disk-growth">
                    <DiskGrowthStates />
                </div>
            </Block>
            <Block name="Network storage on its page">
                <div id="network-section">
                    <NetworkSection page={page(nas)} />
                </div>
            </Block>
            <Block name="Network storage: another address">
                <div id="network-changing" className="flex flex-col gap-8">
                    <NetworkSection
                        page={page(nas, { addressChange: change })}
                    />
                    <NetworkSection
                        page={page(nas, {
                            addressChange: {
                                ...change,
                                status: 'failed',
                                failure:
                                    'Another storage answers there, or a folder without this storage’s data. Nothing was changed.',
                            },
                        })}
                    />
                </div>
            </Block>
            <HandoverStates />
            <Block name="Bring the disk of a dead server along">
                <div id="bring-disk">
                    <StorageStep
                        step={bringStep}
                        confirmed={false}
                        onPick={nothing}
                        onConfirm={nothing}
                        onAdded={nothing}
                    />
                </div>
            </Block>
            <Block name="Found disks launchroom knows">
                <div
                    id="known-disks"
                    className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3"
                >
                    <FoundDiskCard
                        disk={known}
                        server="server-2"
                        onUse={nothing}
                    />
                    <FoundDiskCard
                        disk={{
                            ...known,
                            action: 'fork',
                            suggestedName: 'data-disk-copy',
                            services: 0,
                        }}
                        server="server-2"
                        onUse={nothing}
                    />
                </div>
            </Block>
            <Block name="Other storage on a server’s page">
                <ServerStorages storages={storages.slice(0, 6)} />
            </Block>
            <div className="grid items-start gap-6 lg:grid-cols-2">
                <Block name="Add storage: pick">
                    <div className="flex flex-col gap-6 rounded-2xl border bg-card p-6">
                        <PickDisk
                            servers={hosts}
                            onPick={() => undefined}
                            heading={
                                <p className="type-heading">Add storage</p>
                            }
                        />
                    </div>
                </Block>
                <Block name="Add storage: format a new disk">
                    <div className="rounded-2xl border bg-card p-6">
                        <UseDisk
                            picked={{ host: hosts[0], disk: blank }}
                            onBack={() => undefined}
                            onDone={() => undefined}
                            title="h4"
                            description="p"
                        />
                    </div>
                </Block>
                <Block name="Replace or move a server: where the data goes">
                    <div className="rounded-2xl border bg-background p-6">
                        <StorageStep
                            step={step}
                            confirmed={false}
                            onPick={nothing}
                            onConfirm={nothing}
                            onAdded={nothing}
                        />
                    </div>
                </Block>
                <Block name="Replace or move a server: no room">
                    <div className="rounded-2xl border bg-background p-6">
                        <StorageStep
                            step={fullStep}
                            confirmed={false}
                            onPick={nothing}
                            onConfirm={nothing}
                            onAdded={nothing}
                        />
                    </div>
                </Block>
                <Block name="Restore: where the data goes">
                    <div className="rounded-2xl border bg-card p-6">
                        <RestorePlaceView
                            plan={restorePlan}
                            place={storages[0].id}
                            warnings={[]}
                            needsConfirmation={false}
                            confirmed={false}
                            onPick={nothing}
                            onConfirm={nothing}
                            onAdded={nothing}
                        />
                    </div>
                </Block>
                <Block name="Restore: the disk is gone">
                    <div className="rounded-2xl border bg-card p-6">
                        <RestorePlaceView
                            plan={{
                                ...restorePlan,
                                places: restorePlan.places.slice(1, 2),
                                current: null,
                                suggested: 'own',
                                lost: 'data-disk',
                            }}
                            place="own"
                            warnings={[
                                'The size is an estimate from its backup.',
                            ]}
                            needsConfirmation
                            confirmed={false}
                            onPick={nothing}
                            onConfirm={nothing}
                            onAdded={nothing}
                        />
                    </div>
                </Block>
                <Block name="Restore: no room, no other place">
                    <div className="rounded-2xl border bg-card p-6">
                        <RestorePlaceView
                            plan={{
                                ...restorePlan,
                                places: [],
                                suggested: null,
                                refusal:
                                    'Needs 58 GB, 12 GB free. Free up space or add a disk.',
                            }}
                            place={null}
                            warnings={[]}
                            needsConfirmation={false}
                            confirmed={false}
                            onPick={nothing}
                            onConfirm={nothing}
                            onAdded={nothing}
                        />
                    </div>
                </Block>
                <Block name="Recovery: data in two places">
                    <div className="flex flex-col gap-4 rounded-2xl border bg-background p-6">
                        <VolumeDoubts doubts={[doubt]} />
                    </div>
                </Block>
                <Block name="Move: more than one volume">
                    <div className="rounded-2xl border bg-card p-6">
                        <MoveStorageForm
                            plan={{
                                ...plan,
                                service: 'shop',
                                kind: 'app',
                                data: [
                                    {
                                        ...plan.data[0],
                                        mountPath: '/data/uploads',
                                    },
                                    {
                                        ...plan.data[0],
                                        id: 'vol_2',
                                        mountPath: '/data/cache',
                                        bytes: 3 * GB,
                                    },
                                ],
                            }}
                            volumes={['vol_1']}
                            onVolumes={nothing}
                            onDone={nothing}
                            dialog={false}
                        />
                    </div>
                </Block>
                <Block name="Move: where to">
                    <div className="rounded-2xl border bg-card p-6">
                        <MoveStorageForm
                            plan={plan}
                            onDone={() => undefined}
                            dialog={false}
                        />
                    </div>
                </Block>
                <Block name="Move: only a slow storage left">
                    <div className="rounded-2xl border bg-card p-6">
                        <MoveStorageForm
                            plan={{ ...plan, targets: targets.slice(1) }}
                            onDone={() => undefined}
                            dialog={false}
                        />
                    </div>
                </Block>
                <Block name="Move: nowhere to go">
                    <div className="rounded-2xl border bg-card p-6">
                        <MoveStorageForm
                            plan={{ ...plan, targets: [] }}
                            onDone={() => undefined}
                            dialog={false}
                        />
                    </div>
                </Block>
                <Block name="Picker for a new service">
                    <div className="rounded-2xl border bg-card p-6">
                        <StorageOptions
                            choices={targets.map((item) => ({
                                id: item.place.key,
                                server: 'server-1',
                                target: item,
                            }))}
                            value={storages[1].id}
                            onChange={() => undefined}
                        />
                    </div>
                </Block>
            </div>
            <Block name="A move, phase by phase">
                <div className="grid items-start gap-4 lg:grid-cols-2">
                    {moves.map((item) => (
                        <StorageMovePanel
                            key={item.id}
                            move={item}
                            canDeleteCopies
                        />
                    ))}
                </div>
            </Block>
        </div>
    );
}
