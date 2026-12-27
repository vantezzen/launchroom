import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { colorForSlot } from '@/components/charts/palette';
import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { UsageMeter } from '@/components/charts/usage-meter';
import { MetaLine } from '@/components/patterns/meta-line';
import { Section } from '@/components/patterns/section';
import { ServerHibernationLine } from '@/features/hibernation/server-hibernation';
import { formatCores, formatMemory, plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import services from '@/routes/projects/services';
import { account, amount, pressured, sortRows, usageRows } from './usage-rows';
import type { Resource, UsageRow } from './usage-rows';

type Metrics = App.Data.Metrics.ServerMetricsData | undefined;

/** Rows before "Show more". */
const FIRST = 8;

const OTHER = 'var(--chart-other)';

/** A project's colour, grey without one. */
const tone = (slot: number | null): string =>
    slot === null ? OTHER : colorForSlot(slot + 1);

function percent(value: number, total: number | null): string | null {
    if (total === null || total <= 0) {
        return null;
    }

    const share = (value / total) * 100;

    return share > 0 && share < 1 ? '<1%' : `${Math.round(share)}%`;
}

/** "1.6 cores", with two decimals under one core. */
function amountText(value: number, resource: Resource): string {
    return resource === 'cpu'
        ? formatCores(Number(value.toFixed(value < 1 ? 2 : 1)))
        : formatMemory(value);
}

function Amounts({
    value,
    total,
    resource,
    slot,
    other,
}: {
    value: number | null;
    total: number | null;
    resource: Resource;
    slot: number | null;
    /** The other resource, quieter. */
    other?: string | null;
}) {
    if (value === null) {
        return (
            <span className="text-right type-small text-muted-foreground">
                {other ?? 'Not measured yet'}
            </span>
        );
    }

    const share = total !== null && total > 0 ? (value / total) * 100 : null;

    return (
        <span className="flex min-w-0 flex-col items-stretch gap-1.5 type-small tabular-nums">
            <span className="flex items-baseline justify-end gap-2 sm:justify-between">
                <span>{amountText(value, resource)}</span>
                <span className="w-9 text-right text-muted-foreground">
                    {percent(value, total)}
                </span>
            </span>
            {share !== null && (
                <span
                    aria-hidden="true"
                    className="block h-1 w-full overflow-hidden rounded-full bg-hover"
                >
                    <span
                        className="block h-full rounded-full"
                        style={{
                            width: `${Math.min(100, Math.max(share, 1))}%`,
                            backgroundColor: tone(slot),
                        }}
                    />
                </span>
            )}
            {other && (
                <span className="text-right text-muted-foreground sm:text-left">
                    {other}
                </span>
            )}
        </span>
    );
}

const rowClass =
    'grid grid-cols-[minmax(0,1fr)_minmax(6.5rem,auto)] items-center gap-x-5 px-6 py-3.5 sm:grid-cols-[minmax(0,1fr)_11rem]';

function RowName({
    mark,
    name,
    children,
}: {
    mark: ReactNode;
    name: string;
    children: ReactNode;
}) {
    return (
        <span className="flex min-w-0 items-center gap-3">
            <span className="flex size-3.5 shrink-0 items-center justify-center">
                {mark}
            </span>
            <span className="flex min-w-0 flex-col">
                <span className="truncate type-body font-medium">{name}</span>
                {children}
            </span>
        </span>
    );
}

function Dot({ color }: { color: string }) {
    return (
        <span
            aria-hidden="true"
            className="size-2.5 rounded-full"
            style={{ backgroundColor: color }}
        />
    );
}

function Row({
    row,
    resource,
    total,
}: {
    row: UsageRow;
    resource: Resource;
    total: number | null;
}) {
    const otherValue = amount(row, resource === 'cpu' ? 'memory' : 'cpu');
    const other =
        otherValue === null
            ? null
            : resource === 'cpu'
              ? `${formatMemory(otherValue)} memory`
              : amountText(otherValue, 'cpu');
    const amounts = (
        <Amounts
            value={amount(row, resource)}
            total={total}
            resource={resource}
            slot={row.colorSlot}
            other={other}
        />
    );

    if (row.target === null) {
        return (
            <li className={rowClass}>
                <RowName name={row.name} mark={<Dot color={OTHER} />}>
                    <span className="type-small text-muted-foreground">
                        {row.detail}
                    </span>
                </RowName>
                {amounts}
            </li>
        );
    }

    return (
        <li>
            <Link
                href={services.show(row.target).url}
                title={
                    row.limitMb !== null
                        ? `Memory limit ${formatMemory(row.limitMb)}. It caps the service, it isn’t reserved.`
                        : undefined
                }
                className={cn(
                    rowClass,
                    'hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none focus-visible:ring-inset',
                )}
            >
                <RowName
                    name={row.name}
                    mark={<Dot color={tone(row.colorSlot)} />}
                >
                    <MetaLine className="type-small text-muted-foreground">
                        {row.detail}
                        {row.replicas > 1 && plural(row.replicas, 'replica')}
                        {row.rollingOut && 'Rolling out'}
                        {row.draining && 'Draining'}
                    </MetaLine>
                </RowName>
                {amounts}
            </Link>
        </li>
    );
}

/** The meter's segments: services by project, then launchroom's parts and the rest. */
function segments(
    rows: UsageRow[],
    resource: Resource,
    steal: number,
    rest: number,
) {
    const projects = new Map<
        string,
        { key: string; label: string; value: number; slot: number | null }
    >();
    let launchroom = 0;

    for (const row of rows) {
        const value = amount(row, resource) ?? 0;

        if (row.target === null) {
            launchroom += value;
            continue;
        }

        const item = projects.get(row.target.project) ?? {
            key: row.target.project,
            label: row.projectName,
            value: 0,
            slot: row.colorSlot === null ? null : row.colorSlot + 1,
        };
        item.value += value;
        projects.set(row.target.project, item);
    }

    return [
        ...[...projects.values()].sort((a, b) => b.value - a.value),
        {
            key: 'other',
            label: 'launchroom and system',
            value: launchroom + steal + rest,
            slot: null,
            other: true,
        },
    ].filter((item) => item.value > 0);
}

/**
 * "Services" (docs/08 §14, D169): every service by name with its
 * project and launchroom's own parts, largest first by CPU or memory. It
 * opens on the resource closer to its limit. The last rows are what
 * launchroom can't name, so the list adds up to the server's total. The
 * unit is always there: cores or memory, and its share of the server.
 */
export function WhatRunsHere({
    placement,
    metrics,
    cores = null,
    hibernation = null,
}: {
    placement: App.Data.Servers.ServerPlacementData;
    metrics: Metrics;
    /** The server's cores: CPU shows as a share of the server. */
    cores?: number | null;
    /** Memory freed by hibernation (docs/24 §13.5). */
    hibernation?: App.Data.Hibernation.ServerHibernationData | null;
}) {
    const [all, setAll] = useState(false);
    const [chosen, setChosen] = useState<Resource | null>(null);
    const [opened, setOpened] = useState<Resource | null>(null);
    const current = metrics?.current ?? null;

    // Decided by the first sample, so the list doesn't flip under the reader.
    if (opened === null && current !== null) {
        setOpened(pressured(current));
    }

    const resource = chosen ?? opened ?? 'memory';
    const list = sortRows(usageRows(placement.workloads, metrics), resource);
    const visible = all ? list : list.slice(0, FIRST);
    const { used, total, steal, rest } = account(
        list,
        current,
        cores,
        resource,
    );
    const count = list.filter((row) => row.kind === 'service').length;
    const free =
        placement.freeMemoryMb !== null
            ? `${formatMemory(Math.max(0, placement.freeMemoryMb))} memory free for new services`
            : null;
    const partsKnown = (current?.components ?? null) !== null;
    // Less than this is measuring noise, not something to explain.
    const noise = resource === 'cpu' ? 0.02 : 32;

    return (
        <Section
            title="Services"
            description={
                count > 0
                    ? `${plural(count, 'service')}${free ? `, ${free}` : ''}`
                    : undefined
            }
            actions={
                current !== null ? (
                    <TimeRangeSelect<Resource>
                        label="Sort by"
                        value={resource}
                        onChange={setChosen}
                        options={[
                            { value: 'cpu', label: 'CPU' },
                            { value: 'memory', label: 'Memory' },
                        ]}
                    />
                ) : undefined
            }
        >
            <div className="overflow-hidden rounded-xl border bg-card shadow-card">
                {used !== null && total !== null && total > 0 && (
                    <div className="flex flex-col gap-3 border-b px-6 py-5">
                        <p className="flex items-baseline justify-between gap-4 type-body tabular-nums">
                            <span>
                                {resource === 'cpu'
                                    ? `${used.toFixed(1)} of ${formatCores(total)} in use`
                                    : `${formatMemory(used)} of ${formatMemory(total)} in use`}
                            </span>
                            <span className="text-muted-foreground">
                                {percent(used, total)}
                            </span>
                        </p>
                        <UsageMeter
                            items={segments(list, resource, steal, rest)}
                            total={total}
                            max={3}
                            label={
                                resource === 'cpu'
                                    ? 'CPU by project'
                                    : 'Memory by project'
                            }
                            format={(value) => amountText(value, resource)}
                        />
                    </div>
                )}
                {hibernation && (
                    <ServerHibernationLine hibernation={hibernation} />
                )}
                {count === 0 && (
                    <p className="border-b px-6 py-5 type-body text-muted-foreground last:border-b-0">
                        No services run here yet.
                    </p>
                )}
                {list.length > 0 && (
                    <ul className="divide-y">
                        {visible.map((row) => (
                            <Row
                                key={row.key}
                                row={row}
                                resource={resource}
                                total={total}
                            />
                        ))}
                    </ul>
                )}
                {list.length > visible.length && (
                    <button
                        type="button"
                        onClick={() => setAll(true)}
                        className="w-full border-t px-6 py-3 text-left type-small text-muted-foreground hover:bg-hover hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none focus-visible:ring-inset"
                    >
                        Show {list.length - visible.length} more, together{' '}
                        {amountText(
                            list
                                .slice(visible.length)
                                .reduce(
                                    (sum, row) =>
                                        sum + (amount(row, resource) ?? 0),
                                    0,
                                ),
                            resource,
                        )}
                    </button>
                )}
                {steal > noise && (
                    <div className={cn(rowClass, 'border-t')}>
                        <RowName
                            name="Other customers"
                            mark={<Dot color={OTHER} />}
                        >
                            <span className="type-small text-muted-foreground">
                                CPU your provider gave to someone else
                            </span>
                        </RowName>
                        <Amounts
                            value={steal}
                            total={total}
                            resource={resource}
                            slot={null}
                        />
                    </div>
                )}
                {used !== null && rest > noise && (
                    <div className={cn(rowClass, 'border-t')}>
                        <RowName
                            name="Everything else"
                            mark={<Dot color={OTHER} />}
                        >
                            <span className="type-small text-muted-foreground">
                                {partsKnown
                                    ? 'The system, Docker and programs launchroom didn’t start'
                                    : 'The system, Docker and launchroom itself. Update launchroom on this server to see its parts.'}
                            </span>
                        </RowName>
                        <Amounts
                            value={rest}
                            total={total}
                            resource={resource}
                            slot={null}
                        />
                    </div>
                )}
            </div>
        </Section>
    );
}
