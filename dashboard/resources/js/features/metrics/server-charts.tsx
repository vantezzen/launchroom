import { ChartLine } from 'lucide-react';
import { useMemo } from 'react';
import type { ReactNode } from 'react';
import { TimeSeriesChart } from '@/components/charts/time-series-chart';
import type { TimeSeries } from '@/components/charts/time-series-chart';
import { EmptyState } from '@/components/patterns/empty-state';
import { Section } from '@/components/patterns/section';
import { Skeleton } from '@/components/ui/skeleton';
import { deployMarkers, points } from '@/features/metrics/format';
import { rangeWords } from '@/lib/observe-scope';
import { formatBandwidth, formatBytes, formatRate } from '@/lib/format';

type Metrics = App.Data.Metrics.ServerMetricsData;

function last(values: (number | null)[]): number | null {
    for (let i = values.length - 1; i >= 0; i--) {
        if (values[i] !== null) {
            return values[i];
        }
    }

    return null;
}

function peak(values: (number | null)[] | undefined): number {
    return Math.max(0, ...(values ?? []).map((v) => v ?? 0));
}

/**
 * The CPU chart's lines (D168): one line while the host takes nothing;
 * with steal of 1% or more in the range, the server's own use and the
 * share other customers of the host took apart; disk wait (not part of
 * CPU in use) once it reaches 5%.
 */
export function cpuSeries(
    host: App.Data.Metrics.HostSeriesData,
    times: number[],
): TimeSeries[] {
    const steal = host.stealPct ?? [];
    const iowait = host.iowaitPct ?? [];
    const out: TimeSeries[] = [];

    if (peak(steal) >= 1) {
        out.push(
            {
                key: 'own',
                label: 'Used by this server',
                slot: 1,
                points: points(
                    host.cpuPct.map((v, i) =>
                        v === null ? null : Math.max(0, v - (steal[i] ?? 0)),
                    ),
                    times,
                ),
            },
            {
                key: 'steal',
                label: 'Taken by other customers',
                slot: 3,
                points: points(steal, times),
            },
        );
    } else {
        out.push({
            key: 'cpu',
            label: 'CPU',
            slot: 1,
            points: points(host.cpuPct, times),
        });
    }

    if (peak(iowait) >= 5) {
        out.push({
            key: 'iowait',
            label: 'Waiting for the disk',
            slot: 2,
            points: points(iowait, times),
        });
    }

    return out;
}

function ChartCard({
    title,
    now,
    children,
}: {
    title: string;
    now: string | null;
    children: ReactNode;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-3 rounded-[14px] border bg-card p-5 shadow-[0_1px_2px_rgb(0_0_0/0.04)] dark:shadow-none">
            <div className="flex items-baseline justify-between gap-3">
                <h3 className="type-heading">{title}</h3>
                {now && (
                    <span className="type-small text-muted-foreground tabular-nums">
                        {now}
                    </span>
                )}
            </div>
            {children}
        </div>
    );
}

/**
 * Server page → Resources (docs/15 §2.5): full-size charts of CPU, memory,
 * disk and network over the page's range, and public traffic for edges,
 * each with the deploy markers of the services that ran here. Charts
 * without data are left out (design-system §9); without any, the section
 * doesn't render.
 */
export function ServerCharts({
    metrics,
    range,
    actions,
}: {
    metrics: Metrics | undefined;
    range: string;
    /** The range select (server page → Resources tab). */
    actions?: ReactNode;
}) {
    const times = useMemo(
        () => (metrics?.timestamps ?? []).map((t) => Date.parse(t)),
        [metrics],
    );
    const markers = useMemo(() => deployMarkers(metrics?.deploys), [metrics]);

    const description = rangeWords(range);

    if (!metrics) {
        return (
            <Section
                title="Resources"
                description={description}
                actions={actions}
            >
                <div
                    aria-busy="true"
                    aria-label="Loading resources"
                    className="grid grid-cols-1 gap-4 lg:grid-cols-2"
                >
                    {[0, 1, 2, 3].map((card) => (
                        <Skeleton
                            key={card}
                            className="h-[252px] rounded-[14px]"
                        />
                    ))}
                </div>
            </Section>
        );
    }

    const host = metrics.host;
    const percent = (v: number) => `${Math.round(v)}%`;
    const one = (
        key: string,
        label: string,
        values: (number | null)[],
    ): TimeSeries[] => [{ key, label, points: points(values, times) }];
    const charts: {
        key: string;
        title: string;
        now: string | null;
        node: ReactNode;
    }[] = [];

    if (host.cpuPct.length > 0) {
        const now = last(host.cpuPct);
        charts.push({
            key: 'cpu',
            title: 'CPU',
            now: now === null ? null : `${Math.round(now)}% now`,
            node: (
                <TimeSeriesChart
                    markGaps
                    title="CPU in use"
                    series={cpuSeries(host, times)}
                    yMax={100}
                    formatValue={percent}
                    markers={markers}
                    height={180}
                />
            ),
        });
    }

    if (host.memPct.length > 0) {
        const now = last(host.memUsedMb);
        charts.push({
            key: 'memory',
            title: 'Memory',
            now: now === null ? null : `${formatBytes(now * 1024 * 1024)} now`,
            node: (
                <TimeSeriesChart
                    markGaps
                    title="Memory in use"
                    series={one('mem', 'Memory', host.memPct)}
                    yMax={100}
                    formatValue={percent}
                    markers={markers}
                    height={180}
                />
            ),
        });
    }

    if (host.diskPct.length > 0) {
        const now = last(host.diskPct);
        charts.push({
            key: 'disk',
            title: 'Disk',
            now: now === null ? null : `${Math.round(now)}% used`,
            node: (
                <TimeSeriesChart
                    markGaps
                    title="Disk used"
                    series={one('disk', 'Disk', host.diskPct)}
                    yMax={100}
                    formatValue={percent}
                    markers={markers}
                    height={180}
                />
            ),
        });
    }

    if (host.netRxBps.length > 0 || host.netTxBps.length > 0) {
        const rx = last(host.netRxBps);
        const tx = last(host.netTxBps);
        charts.push({
            key: 'network',
            title: 'Network',
            now:
                rx === null && tx === null
                    ? null
                    : `↓ ${formatBandwidth(rx ?? 0)}  ↑ ${formatBandwidth(tx ?? 0)}`,
            node: (
                <TimeSeriesChart
                    markGaps
                    title="Network traffic"
                    series={[
                        {
                            key: 'rx',
                            label: 'Received',
                            slot: 1,
                            points: points(host.netRxBps, times),
                        },
                        {
                            key: 'tx',
                            label: 'Sent',
                            slot: 2,
                            points: points(host.netTxBps, times),
                        },
                    ]}
                    formatValue={formatBandwidth}
                    markers={markers}
                    height={180}
                />
            ),
        });
    }

    if (metrics.traffic) {
        charts.push({
            key: 'traffic',
            title: 'Requests',
            now: `${formatRate(metrics.traffic.totals.requestsPerSecond)} req/s avg`,
            node: (
                <TimeSeriesChart
                    markGaps
                    title="Requests per second through this server"
                    series={one(
                        'rps',
                        'Requests/s',
                        metrics.traffic.requestsPerSecond,
                    )}
                    formatValue={formatRate}
                    markers={markers}
                    height={180}
                />
            ),
        });
    }

    if (charts.length === 0) {
        return (
            <Section
                title="Resources"
                description={description}
                actions={actions}
            >
                <EmptyState icon={ChartLine} title="No data yet">
                    Charts appear a few minutes after this server starts
                    reporting.
                </EmptyState>
            </Section>
        );
    }

    return (
        <Section title="Resources" description={description} actions={actions}>
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                {charts.map((chart) => (
                    <ChartCard
                        key={chart.key}
                        title={chart.title}
                        now={chart.now}
                    >
                        {chart.node}
                    </ChartCard>
                ))}
            </div>
        </Section>
    );
}
