import type { ReactNode } from 'react';
import {
    HandoverPanel,
    TakeoverNotes,
} from '@/features/storage/handover-panel';
import { VolumeAccessBody } from '@/features/storage/volume-access-dialog';
import { ServerMoveForm } from '@/features/storage/server-move-dialog';

/** D170, docs/14 §13.8: a disk or a service that changes servers without a copy. */

type Move = App.Data.Moves.HandoverData;
type Plan = App.Data.Moves.HandoverPlanData;

const device = (kind: App.Enums.DeviceKind): App.Data.Servers.DeviceData => ({
    kind,
    detected: kind,
    overridden: false,
    model: null,
    provider: null,
    providerName: null,
    virtualized: false,
});

const item = (
    service: string,
    status: App.Enums.Moves.MoveItemStatus,
    message: string | null = null,
): App.Data.Moves.ServerMoveItemData => ({
    id: `smi_${service}`,
    instanceId: `ins_${service}`,
    name: service,
    service,
    scope: 'shop / production',
    kind: 'in_place',
    status,
    failedStep: null,
    message,
    expectedBytes: null,
    copiedBytes: null,
    attempts: 1,
    stoppedAt: null,
    startedAt: null,
    finishedAt: null,
    canRetry: status === 'failed',
    canStop: false,
    processes: [],
    href: '#',
    stream: false,
    checking: false,
    loadingImage: false,
});

export const sampleMove: Move = {
    id: 'mov_1',
    scope: 'storage',
    status: 'running',
    phase: 'attaching',
    storage: 'data-disk',
    source: 'server-1',
    target: 'server-2',
    sourceDevice: device('cloud'),
    targetDevice: device('minipc'),
    backupFirst: false,
    items: [item('postgres', 'preparing'), item('uploads', 'preparing')],
    error: null,
    canRetry: false,
    canCancel: true,
    canClose: false,
    asksOff: false,
    waitsForSource: false,
    sourceOff: false,
    createdAt: new Date(Date.now() - 4 * 60_000).toISOString(),
    finishedAt: null,
};

const moves: [string, Partial<Move>][] = [
    [
        'Preparing, one couldn’t be built',
        {
            phase: 'preparing',
            items: [
                item('postgres', 'pending'),
                item('api', 'failed', 'The build for arm64 failed.'),
            ],
        },
    ],
    ['Letting go', { phase: 'releasing' }],
    ['Waiting for the disk', {}],
    ['The old server went away', { phase: 'releasing', asksOff: true }],
    [
        'A database after someone said that it is off',
        { phase: 'starting', waitsForSource: true },
    ],
    [
        'One doesn’t start',
        {
            phase: 'starting',
            canCancel: false,
            canClose: true,
            items: [
                item('postgres', 'done'),
                item('uploads', 'failed', 'It stopped again after 3 seconds.'),
            ],
        },
    ],
    [
        'A service on shared storage',
        {
            scope: 'service',
            storage: 'cabinet',
            phase: 'releasing',
            items: [item('uploads', 'preparing')],
        },
    ],
    [
        'Moved',
        {
            phase: 'ended',
            status: 'completed',
            canCancel: false,
            finishedAt: new Date().toISOString(),
        },
    ],
];

const plan: Plan = {
    storage: 'data-disk',
    from: 'server-1',
    target: 'srv_2',
    targets: [
        {
            id: 'srv_2',
            name: 'server-2',
            reason: null,
            device: device('minipc'),
        },
        {
            id: 'srv_3',
            name: 'home-nuc',
            reason: 'Offline',
            device: device('nas'),
        },
    ],
    services: [
        {
            id: 'ins_1',
            name: 'postgres',
            logo: 'postgres',
            scope: 'shop / production',
            note: null,
            lastBackupAt: new Date(Date.now() - 5 * 3_600_000).toISOString(),
        },
        {
            id: 'ins_2',
            name: 'uploads',
            logo: 'node',
            scope: 'shop / production',
            note: 'Built again for arm64',
            lastBackupAt: null,
        },
        {
            id: 'ins_3',
            name: 'cache',
            logo: 'redis',
            scope: 'shop / staging',
            note: null,
            lastBackupAt: null,
        },
    ],
    blockers: [],
    canBackUpFirst: true,
    asksOff: false,
    offWarning: null,
};

const forms: [string, string, 'disk' | 'service', Plan, boolean][] = [
    ['move-disk', 'Move a disk', 'disk', plan, false],
    [
        'take-over-disk',
        'Take a disk over from a dead server',
        'disk',
        {
            ...plan,
            canBackUpFirst: false,
            asksOff: true,
            offWarning:
                'If server-1 is still running with this disk, both servers write to it and the data is destroyed.',
        },
        true,
    ],
    [
        'move-service',
        'Move a service on shared storage',
        'service',
        { ...plan, storage: 'cabinet', services: plan.services.slice(1, 2) },
        false,
    ],
    [
        'move-refused',
        'It can’t move yet',
        'service',
        {
            ...plan,
            storage: 'cabinet',
            services: plan.services.slice(1, 2),
            canBackUpFirst: false,
            blockers: [
                'A backup of uploads is running. Try again when it is over.',
            ],
        },
        false,
    ],
];

const access: [
    string,
    Pick<App.Data.Canvas.VolumeData, 'severalServers' | 'accessRefusal'>,
][] = [
    [
        'One volume on several servers',
        { severalServers: false, accessRefusal: null },
    ],
    [
        'Back to one server',
        {
            severalServers: true,
            accessRefusal: 'Scale uploads to one replica first.',
        },
    ],
];

export function HandoverStates() {
    return (
        <>
            <div
                id="handover-moves"
                className="grid items-start gap-6 lg:grid-cols-2"
            >
                {moves.map(([name, overrides]) => (
                    <Block key={name} name={`Another server: ${name}`}>
                        <HandoverPanel
                            move={{ ...sampleMove, ...overrides }}
                            canManage
                        />
                    </Block>
                ))}
            </div>
            <Block name="After a takeover: the old server came back">
                <div id="takeover-note">
                    <TakeoverNotes
                        canManage
                        takeovers={[
                            {
                                id: 'vto_1',
                                title: 'postgres ran on two servers',
                                text: 'server-1 came back and was still running postgres, so launchroom stopped it there. Both may have written to the same files between 14:02 and 14:09. Check the data or restore a backup.',
                                canClose: true,
                            },
                        ]}
                    />
                </div>
            </Block>
            <div
                id="volume-access"
                className="grid items-start gap-6 lg:grid-cols-2"
            >
                {access.map(([name, volume]) => (
                    <Block key={name} name={name}>
                        <div className="flex flex-col gap-6 rounded-2xl border bg-card p-6">
                            <VolumeAccessBody
                                service="uploads"
                                volume={{
                                    id: 'vol_1',
                                    mountPath: '/data/uploads',
                                    storageName: 'nas',
                                    ...volume,
                                }}
                                unprotected
                                title="h4"
                                description="p"
                            />
                        </div>
                    </Block>
                ))}
            </div>
            <div className="grid items-start gap-6 lg:grid-cols-2">
                {forms.map(([id, name, kind, sample, fixed]) => (
                    <Block key={id} name={name}>
                        <div id={id} className="rounded-2xl border bg-card p-6">
                            <ServerMoveForm
                                moving={{
                                    kind,
                                    id: 'x',
                                    name:
                                        kind === 'disk'
                                            ? 'data-disk'
                                            : 'uploads',
                                }}
                                plan={sample}
                                fixed={fixed}
                                target="srv_2"
                                onTarget={() => undefined}
                                onDone={() => undefined}
                                dialog={false}
                            />
                        </div>
                    </Block>
                ))}
            </div>
        </>
    );
}

function Block({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{name}</p>
            {children}
        </div>
    );
}
