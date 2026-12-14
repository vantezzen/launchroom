import type { ReactNode } from 'react';
import { CopyCard } from '@/features/buckets/copy-card';

/**
 * D160: a Bucket service's standby copy on another server. No copy yet
 * (and why one can't be set up), the first copy, in sync, behind, failing,
 * the delete guard, the switch while the bucket's server is offline, the
 * old server rejoining. "Keep a copy on another server" opens the sheet
 * that picks the server. Sample data; nothing posts.
 */

export const title = 'Bucket copy on another server';

const NOW = Date.parse('2026-12-13T14:05:00Z');
const at = (minutesAgo: number): string =>
    new Date(NOW - minutesAgo * 60_000).toISOString();
const route: [string, string, string] = ['prj_x', 'env_x', 'svc_x'];

const servers: App.Data.Buckets.BucketCopyServerData[] = [
    {
        id: 'srv_2',
        name: 'server-2',
        eligible: true,
        reason: null,
        needMb: 2150,
        freeMb: 40960,
    },
    {
        id: 'srv_3',
        name: 'build-1',
        eligible: false,
        reason: 'build-1 doesn’t run apps.',
        needMb: 2150,
        freeMb: 90000,
    },
];

const base: App.Data.Buckets.BucketCopySettingsData = {
    copy: null,
    unavailable: null,
    servers,
    primary: 'server-1',
    primaryOnline: true,
    primaryLastSeenAt: at(0),
    sizeMb: 1024,
    canManage: true,
};

const synced: App.Data.Buckets.BucketCopyStatusData = {
    server: 'server-2',
    serverOnline: true,
    status: 'active',
    lastSyncedAt: at(0.5),
    lastPassAt: at(0.3),
    objects: 5120,
    bytes: 2147483648,
    objectsBehind: 0,
    bytesBehind: 0,
    pendingDeletes: 0,
    guardSince: null,
    approvedDeletes: null,
    error: null,
    errorSince: null,
    failedOverAt: null,
    failedOverFrom: null,
    createdAt: at(600),
};

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex max-w-3xl flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

export default function BsBucketCopyStates() {
    return (
        <div className="flex flex-col gap-8">
            <State label="Copy: none yet">
                <CopyCard settings={base} route={route} now={NOW} />
            </State>
            <State label="Copy: one server only">
                <CopyCard
                    settings={{ ...base, servers: [] }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: files at a provider">
                <CopyCard
                    settings={{
                        ...base,
                        servers: [],
                        unavailable:
                            'A provider keeps these files, so there is no copy on another server.',
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: first copy running">
                <CopyCard
                    settings={{
                        ...base,
                        copy: {
                            ...synced,
                            status: 'copying',
                            lastSyncedAt: null,
                            objectsBehind: 1204,
                            bytesBehind: 734003200,
                        },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: in sync">
                <CopyCard
                    settings={{ ...base, copy: synced }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: behind">
                <CopyCard
                    settings={{
                        ...base,
                        copy: { ...synced, lastSyncedAt: at(4) },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: sync failing">
                <CopyCard
                    settings={{
                        ...base,
                        copy: {
                            ...synced,
                            lastSyncedAt: at(42),
                            error: 'can’t reach the copy on server-2: connection refused',
                            errorSince: at(40),
                        },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: deletions held back">
                <CopyCard
                    settings={{
                        ...base,
                        copy: {
                            ...synced,
                            guardSince: at(3),
                            pendingDeletes: 1240,
                        },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: server-1 offline">
                <CopyCard
                    settings={{
                        ...base,
                        primaryOnline: false,
                        primaryLastSeenAt: at(2),
                        copy: {
                            ...synced,
                            lastSyncedAt: at(5),
                            objectsBehind: 12,
                            bytesBehind: 40960,
                        },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: server-1 rejoining after the switch">
                <CopyCard
                    settings={{
                        ...base,
                        primary: 'server-2',
                        copy: {
                            ...synced,
                            server: 'server-1',
                            serverOnline: false,
                            status: 'rejoining',
                            failedOverAt: at(1),
                            failedOverFrom: 'server-1',
                        },
                    }}
                    route={route}
                    now={NOW}
                />
            </State>
            <State label="Copy: viewer">
                <CopyCard
                    settings={{ ...base, canManage: false, copy: synced }}
                    route={route}
                    now={NOW}
                />
            </State>
        </div>
    );
}
