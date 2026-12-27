import type { ReactNode } from 'react';
import { StatTile } from '@/components/charts/stat-tile';
import { RangeSelect } from '@/components/charts/time-range-select';
import { Section } from '@/components/patterns/section';
import { RANGE_SETS } from '@/lib/observe-scope';
import { formatCores } from '@/lib/format';
import { formatOf } from '@/features/servers/format';

type MetricsRange = (typeof RANGE_SETS.resources)[number];

type Metrics = App.Data.Metrics.ServerMetricsData | undefined;

function times(metrics: Metrics): number[] | undefined {
    return metrics?.timestamps.map((t) => new Date(t).getTime());
}

function hasData(values: (number | null)[] | undefined): boolean {
    return (values ?? []).filter((v) => v !== null).length >= 2;
}

/** Whether the Usage tiles show: a current sample or a CPU series. */
export function hasUsage(metrics: Metrics): boolean {
    return (
        (metrics?.current ?? null) !== null || hasData(metrics?.host?.cpuPct)
    );
}

/**
 * Resources over time (direction §9.2): CPU, memory and disk as stat tiles
 * with one signal sparkline each. Without samples the tiles fall back to
 * the specs (or hide), never an empty chart.
 */
export function ServerUsage({
    metrics,
    specs,
    range,
    onRangeChange,
    children,
}: {
    metrics: Metrics;
    specs: App.Data.Servers.ServerSpecsData | null;
    range: MetricsRange;
    onRangeChange: (range: MetricsRange) => void;
    /** Under the tiles: "More charts". */
    children?: ReactNode;
}) {
    const current = metrics?.current ?? null;
    const host = metrics?.host;
    const series = (
        values: (number | null)[] | undefined,
        format: (v: number) => string,
    ) =>
        hasData(values)
            ? {
                  values: values ?? [],
                  times: times(metrics),
                  min: 0,
                  max: 100,
                  format,
                  markGaps: true,
              }
            : undefined;
    const pct = (v: number) => `${Math.round(v)}%`;
    const cpuPct = current?.cpuPct ?? null;
    const memPct =
        current?.memUsedMb != null && current.memTotalMb
            ? (current.memUsedMb / current.memTotalMb) * 100
            : null;
    // One disk size on every surface: the reported spec (the hero's), the
    // sample's total only without it (design-system §3.3).
    const diskTotal = specs?.diskTotalMb ?? current?.diskTotalMb ?? null;
    // The big number is the latest sample; the sparkline is the range.
    const now = <span className="type-small text-muted-foreground">now</span>;

    if (!hasUsage(metrics)) {
        return null;
    }

    return (
        <Section
            id="usage"
            className="scroll-mt-20"
            title="Usage"
            actions={
                <RangeSelect
                    page="resources"
                    value={range}
                    onChange={onRangeChange}
                />
            }
        >
            <div className="grid gap-5 sm:grid-cols-3">
                <StatTile
                    label="CPU"
                    value={cpuPct !== null ? String(Math.round(cpuPct)) : null}
                    unit="%"
                    action={now}
                    hint={
                        cpuPct !== null && specs?.cpus
                            ? `${((cpuPct / 100) * specs.cpus).toFixed(1)} of ${formatCores(specs.cpus)}`
                            : specs?.cpus
                              ? formatCores(specs.cpus)
                              : undefined
                    }
                    series={series(host?.cpuPct, pct)}
                />
                <StatTile
                    label="Memory"
                    value={memPct !== null ? String(Math.round(memPct)) : null}
                    unit="%"
                    action={now}
                    hint={
                        current?.memUsedMb != null && current.memTotalMb
                            ? formatOf(current.memUsedMb, current.memTotalMb)
                            : undefined
                    }
                    series={series(host?.memPct, pct)}
                />
                <StatTile
                    label="Disk"
                    value={
                        current?.diskPct != null
                            ? String(Math.round(current.diskPct))
                            : null
                    }
                    unit="%"
                    action={now}
                    hint={
                        current?.diskPct != null && diskTotal
                            ? formatOf(
                                  (current.diskPct / 100) * diskTotal,
                                  diskTotal,
                              )
                            : undefined
                    }
                    series={series(host?.diskPct, pct)}
                />
            </div>
            {children}
        </Section>
    );
}
