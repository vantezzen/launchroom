import type { ReactNode } from 'react';
import { TimeSeriesChart } from '@/components/charts/time-series-chart';
import { cpuSeries } from '@/features/metrics/server-charts';
import { CpuStealNotice } from '@/features/servers/cpu-steal-notice';
import {
    ServerTestOffer,
    ServerTestSection,
} from '@/features/servers/server-test';

/**
 * D168: CPU taken by other customers of the host and "Test this server".
 * The sustained-steal notice, the CPU chart with steal as its own line,
 * the one-time offer and the Server test section in each state. Sample
 * data; nothing posts unless a button is clicked.
 */

export const title = 'CPU steal and the server test';

const SERVER = 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK';

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

type Line = App.Data.Servers.ServerTestLineData;

const line = (
    key: string,
    label: string,
    value: string,
    detail: string,
    state: App.Enums.HealthCheckState = 'ok',
): Line => ({ key, label, value, detail, state });

const okReport: App.Data.Servers.ServerTestReportData = {
    testedAt: minutesAgo(3),
    durationSeconds: 54,
    state: 'ok',
    headline: 'This server performs as expected',
    cpu: [
        line(
            'single',
            'One core',
            '162 MB/s',
            'About as fast as a dedicated server core.',
        ),
        line(
            'all',
            'All 4 cores',
            '598 MB/s',
            'All cores work at full speed together.',
        ),
        line(
            'steal',
            'Shared with other customers',
            '0.4%',
            'Got its full CPU during the test.',
        ),
        line(
            'steady',
            'Steadiness',
            'Steady',
            'One core kept the same speed from second to second.',
        ),
    ],
    disk: [
        line('write', 'Writing', '1,240 MB/s', 'Like a local NVMe SSD.'),
        line('read', 'Reading', '2.1 GB/s', 'Like a local NVMe SSD.'),
        line(
            'random',
            'Small reads',
            '14,200 per second',
            'Like a local SSD. Databases read fast.',
        ),
        line(
            'fsync',
            'Saved writes',
            'Up to 2.4 ms',
            'Databases commit fast, 0.9 ms typically.',
        ),
    ],
    diskSkipped: null,
};

const sharedReport: App.Data.Servers.ServerTestReportData = {
    testedAt: minutesAgo(60 * 26),
    durationSeconds: 55,
    state: 'warning',
    headline: 'Other customers on this host slow down its CPU',
    cpu: [
        line(
            'single',
            'One core',
            '61 MB/s',
            'About 41% of a dedicated server core, common for shared plans.',
        ),
        line(
            'all',
            'All 6 cores',
            '149 MB/s',
            'With every core busy, each does 41% of what it does alone. The cores are likely shared with other customers.',
            'warning',
        ),
        line(
            'steal',
            'Shared with other customers',
            '23%',
            'Other customers on this host took this share of its CPU during the test, so apps run slower than the plan promises. Ask the provider about it or move to another server.',
            'warning',
        ),
        line(
            'steady',
            'Steadiness',
            'Varies 46%',
            'One core’s speed dropped a lot from second to second, a sign of busy neighbours even where the host doesn’t report them.',
            'warning',
        ),
    ],
    disk: [
        line(
            'write',
            'Writing',
            '96 MB/s',
            'Like network storage. Fine for most apps.',
        ),
        line(
            'read',
            'Reading',
            '210 MB/s',
            'Like network storage or a spinning disk.',
        ),
        line(
            'random',
            'Small reads',
            '1,120 per second',
            'Slow for databases: queries that miss the cache wait for the disk.',
            'warning',
        ),
        line(
            'fsync',
            'Saved writes',
            'Up to 41 ms',
            'Slow for databases: a committed write can wait this long, 6.2 ms typically.',
            'warning',
        ),
    ],
    diskSkipped: null,
};

const base: App.Data.Servers.ServerTestData = {
    canRun: true,
    unavailable: null,
    offer: false,
    task: null,
    report: null,
};

const states: { label: string; test: App.Data.Servers.ServerTestData }[] = [
    { label: 'Never tested', test: base },
    {
        label: 'Testing',
        test: {
            ...base,
            task: {
                status: 'leased',
                requestedAt: minutesAgo(0.5),
                finishedAt: null,
                error: null,
            },
        },
    },
    {
        label: 'As expected',
        test: {
            ...base,
            task: {
                status: 'succeeded',
                requestedAt: minutesAgo(4),
                finishedAt: minutesAgo(3),
                error: null,
            },
            report: okReport,
        },
    },
    {
        label: 'Shared CPU, slow disk',
        test: {
            ...base,
            task: {
                status: 'succeeded',
                requestedAt: minutesAgo(60 * 26),
                finishedAt: minutesAgo(60 * 26),
                error: null,
            },
            report: sharedReport,
        },
    },
    {
        label: 'Disk skipped',
        test: {
            ...base,
            report: {
                ...okReport,
                disk: [],
                diskSkipped:
                    'The disk wasn’t tested: it has less than about 1.3 GB free.',
            },
        },
    },
    {
        label: 'Failed, older result kept',
        test: {
            ...base,
            task: {
                status: 'failed',
                requestedAt: minutesAgo(1),
                finishedAt: minutesAgo(1),
                error: 'a server test is already running on this server',
            },
            report: { ...okReport, testedAt: minutesAgo(60 * 24 * 3) },
        },
    },
    {
        label: 'Offline, viewer of an older result',
        test: {
            ...base,
            canRun: false,
            unavailable: 'Tests once fsn-1 is back online.',
            report: okReport,
        },
    },
];

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

function chartHost(): {
    host: App.Data.Metrics.HostSeriesData;
    times: number[];
} {
    const n = 60;
    const now = Date.now();
    const times = Array.from({ length: n }, (_, i) => now - (n - i) * 60_000);
    const steal = times.map((_, i) => 14 + 10 * Math.sin(i / 6) ** 2);
    const own = times.map((_, i) => 22 + 8 * Math.cos(i / 9));
    const iowait = times.map((_, i) => (i > 40 && i < 48 ? 9 : 1));
    const nulls = times.map(() => null);

    return {
        times,
        host: {
            cpuPct: own.map((v, i) => Math.round((v + steal[i]) * 10) / 10),
            stealPct: steal.map((v) => Math.round(v * 10) / 10),
            iowaitPct: iowait,
            memUsedMb: nulls,
            memPct: nulls,
            diskUsedMb: nulls,
            diskPct: nulls,
            netRxBps: nulls,
            netTxBps: nulls,
            load1: nulls,
        },
    };
}

export default function ServerTestStates() {
    const { host, times } = chartHost();

    return (
        <div className="flex flex-col gap-10">
            <State label="Sustained steal: the server notice">
                <CpuStealNotice
                    serverId={SERVER}
                    serverName="fsn-1"
                    canMove
                    steal={{
                        serverId: SERVER,
                        reported: true,
                        stealPct: 22.4,
                        iowaitPct: 1.2,
                        minutes: 60,
                        sustained: true,
                        line: 'Other customers on its host take 22% of its CPU',
                    }}
                />
            </State>
            <State label="CPU chart with steal and disk wait">
                <div className="max-w-xl rounded-[14px] border bg-card p-5">
                    <TimeSeriesChart
                        markGaps
                        title="CPU in use"
                        series={cpuSeries(host, times)}
                        yMax={100}
                        formatValue={(v) => `${Math.round(v)}%`}
                        height={180}
                    />
                </div>
            </State>
            <State label="Offer after the server connected">
                <ServerTestOffer
                    serverId={SERVER}
                    serverName="fsn-1"
                    test={{ ...base, offer: true }}
                />
            </State>
            {states.map((state) => (
                <State key={state.label} label={state.label}>
                    <ServerTestSection
                        serverId={SERVER}
                        test={state.test}
                        live={false}
                    />
                </State>
            ))}
        </div>
    );
}
