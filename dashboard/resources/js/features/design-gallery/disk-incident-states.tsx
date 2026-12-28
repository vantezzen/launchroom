import type { ReactNode } from 'react';
import { DiskPressure } from '@/features/servers/server-disk';
import { WhatRunsHere } from '@/features/servers/what-runs-here';
import { MaintenanceView } from '@/features/service-settings/maintenance-view';
import { SchemaSidebar, SlowNote } from '@/features/sessions/schema-sidebar';
import type { SchemaList } from '@/features/sessions/schema-sidebar';

/**
 * D169: a database that fills the disk. Maintenance of a managed Postgres,
 * the disk's cause and forecast, CPU and memory that add up, and the Data
 * view on a busy database. Sample data; the buttons do nothing.
 */

export const title = 'Disk, database maintenance and what runs here';

const GB = 1024 ** 3;
const MB = 1024 ** 2;
const noop = () => undefined;

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

type Maintenance = App.Data.Databases.DatabaseMaintenanceData;
type Run = App.Data.Databases.DatabaseMaintenanceRunData;

const table = (
    name: string,
    totalBytes: number,
    liveRows: number,
    deadRows: number,
    reclaimableBytes: number | null,
    fits = true,
): App.Data.Databases.DatabaseTableData => ({
    schema: 'public',
    name,
    totalBytes,
    indexBytes: totalBytes * 0.3,
    liveRows,
    deadRows,
    reclaimableBytes,
    fullNeedsBytes: (totalBytes - (reclaimableBytes ?? 0)) * 1.3,
    fits,
    vacuumedAt: minutesAgo(90),
});

const maintenance: Maintenance = {
    engineLabel: 'PostgreSQL',
    serverName: 'fra-1',
    unavailable: null,
    awake: true,
    measuring: false,
    measureError: null,
    measuredAt: minutesAgo(2),
    databaseBytes: 184 * GB,
    freeBytes: 41 * GB,
    diskBytes: 240 * GB,
    tableCount: 14,
    tables: [
        table('website_event', 121 * GB, 48_200_000, 2_100_000, 96 * GB),
        table('event_data', 58 * GB, 301_000_000, 0, 1.2 * GB, false),
        table('session', 4.1 * GB, 9_800_000, 120_000, 420 * MB),
        table('website', 96 * 1024, 14, 2, 0),
    ],
    run: null,
};

const run = (patch: Partial<Run>): Run => ({
    id: 'tsk_gallery',
    status: 'succeeded',
    action: 'vacuum_full',
    table: 'public.website_event',
    startedAt: minutesAgo(12),
    finishedAt: minutesAgo(3),
    cancelling: false,
    beforeBytes: 121 * GB,
    afterBytes: 25 * GB,
    message: null,
    ...patch,
});

const service = (
    id: string,
    name: string,
    project: string,
    colorSlot: number,
    cpu: number,
    mem: number,
): App.Data.Metrics.ServiceUsageSeriesData => ({
    serviceId: `svc_${id}`,
    serviceName: name,
    environmentId: `env_${project}`,
    environmentName: 'production',
    projectId: `prj_${project}`,
    projectName: project,
    colorSlot,
    cpuCores: [cpu],
    memMb: [mem],
    currentCpuCores: cpu,
    currentMemMb: mem,
    replicas: [],
    requests: null,
    connections: null,
});

const services = [
    service('web', 'web', 'Shop', 0, 0.62, 410),
    service('umami', 'umami', 'Analytics', 1, 0.18, 260),
    service('umamidb', 'umami-db', 'Analytics', 1, 0.94, 1480),
    service('api', 'api', 'Shop', 0, 0.07, 190),
];

const component = (
    key: App.Enums.SystemComponent,
    label: string,
    detail: string,
    cpuCores: number,
    memMb: number,
): App.Data.Metrics.SystemComponentUsageData => ({
    component: key,
    label,
    detail,
    cpuCores,
    memMb,
});

const metrics = {
    serverId: 'srv_gallery',
    range: '1h',
    bucketSeconds: 60,
    timestamps: [minutesAgo(0)],
    host: {
        cpuPct: [96],
        memUsedMb: [5200],
        memPct: [64],
        diskUsedMb: [199 * 1024],
        diskPct: [83],
        netRxBps: [null],
        netTxBps: [null],
        load1: [null],
        stealPct: [6],
        iowaitPct: [null],
    },
    current: {
        at: minutesAgo(0),
        cpuPct: 96,
        memUsedMb: 5200,
        memTotalMb: 8192,
        memPct: 64,
        diskUsedMb: 199 * 1024,
        diskTotalMb: 240 * 1024,
        diskPct: 83,
        netRxBps: null,
        netTxBps: null,
        load1: null,
        buildCpuCores: 0.02,
        stealPct: 6,
        components: [
            component(
                'web_traffic',
                'Web traffic',
                'Answers requests to your domains and compresses responses (Caddy). Rises with traffic.',
                1.41,
                310,
            ),
            component(
                'dashboard',
                'Dashboard',
                'This website and its background work',
                0.21,
                640,
            ),
            component(
                'dashboard_database',
                'Dashboard’s database',
                'launchroom’s own data, not one of your databases',
                0.05,
                220,
            ),
        ],
    },
    usedBy: [],
    services,
    deploys: [],
    traffic: null,
} satisfies App.Data.Metrics.ServerMetricsData;

const placement: App.Data.Servers.ServerPlacementData = {
    labels: {},
    allowPreviews: true,
    allowProduction: true,
    canUpdate: true,
    allocatedMemoryMb: 3072,
    freeMemoryMb: 2992,
    allocatedCpus: 4,
    measureLinks: true,
    volumes: [],
    workloads: services.map((usage) => ({
        workloadId: `wl_${usage.serviceId}`,
        serviceId: usage.serviceId,
        serviceName: usage.serviceName,
        environmentId: usage.environmentId,
        environmentName: usage.environmentName,
        projectId: usage.projectId,
        projectName: usage.projectName,
        deploymentId: 'dpl_gallery',
        slot: 0,
        role: 'serving',
        phase: 'healthy',
        active: true,
        memoryMb: 768,
        cpus: 1,
    })),
};

const cause: App.Data.Servers.DiskCauseData = {
    label: 'umami-db',
    detail: 'Analytics / production',
    sizeMb: 184 * 1024,
    href: '#disk-incident',
    service: true,
};

const tables: SchemaList['result'] = {
    op: 'op_gallery',
    status: 'ok',
    durationMs: 40,
    schema: {
        engine: 'postgres',
        groups: [
            {
                name: 'public',
                items: [
                    'event_data',
                    'session',
                    'website',
                    'website_event',
                ].map((name) => ({ name, kind: 'table' })),
            },
        ],
    },
};

const list = (patch: Partial<SchemaList>): SchemaList => ({
    result: tables,
    counting: false,
    countsFailed: false,
    reload: noop,
    ...patch,
});

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-small text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

function MaintenanceState({ data }: { data: Maintenance }) {
    return (
        <div className="flex max-w-3xl flex-col gap-6">
            <MaintenanceView
                data={data}
                busy={false}
                onMeasure={noop}
                onCleanUp={noop}
                onGiveBack={noop}
                onCancel={noop}
            />
        </div>
    );
}

export default function DiskIncidentStates() {
    return (
        <div className="flex flex-col gap-12">
            <State label="Server page: nearly full, and full soon">
                <div className="flex flex-col gap-2">
                    <DiskPressure
                        disk={{
                            totalMb: 240 * 1024,
                            freeMb: 14 * 1024,
                            cause,
                            forecast: null,
                        }}
                    />
                    <DiskPressure
                        disk={{
                            totalMb: 240 * 1024,
                            freeMb: 78 * 1024,
                            cause,
                            forecast: {
                                perDayMb: 24 * 1024,
                                freeMb: 78 * 1024,
                                daysLeft: 3.3,
                            },
                        }}
                    />
                    <DiskPressure
                        disk={{
                            totalMb: 240 * 1024,
                            freeMb: 40 * 1024,
                            cause: {
                                label: 'Images',
                                detail: null,
                                sizeMb: 96 * 1024,
                                href: '#disk-incident',
                                service: false,
                            },
                            forecast: null,
                        }}
                    />
                </div>
            </State>
            <State label="Services: 96% CPU, every part named">
                <div className="max-w-3xl">
                    <WhatRunsHere
                        placement={placement}
                        metrics={metrics}
                        cores={4}
                    />
                </div>
            </State>
            <State label="Maintenance: a table that can be rewritten, one that doesn’t fit">
                <MaintenanceState data={maintenance} />
            </State>
            <State label="Maintenance: rewriting">
                <MaintenanceState
                    data={{
                        ...maintenance,
                        tables: maintenance.tables.slice(0, 1),
                        run: run({
                            status: 'leased',
                            finishedAt: null,
                            beforeBytes: null,
                            afterBytes: null,
                        }),
                    }}
                />
            </State>
            <State label="Maintenance: done">
                <MaintenanceState
                    data={{
                        ...maintenance,
                        databaseBytes: 88 * GB,
                        freeBytes: 137 * GB,
                        tables: [
                            table('website_event', 25 * GB, 48_200_000, 0, 0),
                        ],
                        run: run({}),
                    }}
                />
            </State>
            <State label="Maintenance: refused for lack of space">
                <MaintenanceState
                    data={{
                        ...maintenance,
                        tables: maintenance.tables.slice(1, 2),
                        run: run({
                            status: 'failed',
                            table: 'public.event_data',
                            message:
                                'Rewriting event_data needs up to 74 GB free and the server has 41 GB. The table is unchanged.',
                        }),
                    }}
                />
            </State>
            <State label="Data: names first, counts later, and a database that doesn’t answer">
                <div className="grid gap-8 sm:grid-cols-3">
                    {[
                        list({ counting: true }),
                        list({ countsFailed: true }),
                        list({
                            result: {
                                op: '',
                                status: 'error',
                                timedOut: true,
                                durationMs: 0,
                            },
                        }),
                    ].map((state, index) => (
                        <div key={index} className="flex flex-col gap-2">
                            <SchemaSidebar
                                noun="table"
                                list={state}
                                selection={null}
                                onSelect={noop}
                            />
                        </div>
                    ))}
                </div>
                <SlowNote what="These rows" onRetry={noop} />
            </State>
        </div>
    );
}
