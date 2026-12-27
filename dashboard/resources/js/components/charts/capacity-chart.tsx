import { Table2 } from 'lucide-react';
import { useId, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { cn } from '@/lib/utils';
import { formatTick, formatTooltipTime } from './format';
import { areaD, lineD, nearestIndex, tickTimes } from './geometry';
import { SIGNAL } from './palette';
import { useMeasuredWidth } from './use-measure';

type Point = { t: number; v: number };

type CapacityChartProps = {
    /** Accessible title, also the table caption. */
    title: string;
    used: Point[];
    /** What one thing takes of it, drawn inside `used`; null where it is unknown. */
    part?: { label: string; points: { t: number; v: number | null }[] };
    capacity: number;
    /** Starts at the last point of `used`. */
    prediction?: Point[];
    /** The capacity is reached: the prediction's last point gets this label. */
    fullLabel?: string;
    formatValue: (value: number) => string;
    height?: number;
};

const PAD = { top: 26, right: 12, bottom: 22, left: 52 };
const WARN = 'var(--status-progress)';

/**
 * Something that fills up (design-system §9): its use over time, the
 * capacity as a line on top, and a dashed prediction of where the use leads.
 */
export function CapacityChart({
    title,
    used,
    part,
    capacity,
    prediction = [],
    fullLabel,
    formatValue,
    height = 240,
}: CapacityChartProps) {
    const id = `cap-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const [ref, width] = useMeasuredWidth<HTMLDivElement>();
    const [active, setActive] = useState<number | null>(null);
    const [table, setTable] = useState(false);

    const now = used[used.length - 1];
    const ahead = prediction.slice(1);
    const rows = [
        ...used.map((point, index) => ({
            ...point,
            part: part?.points[index]?.v ?? null,
            predicted: false,
        })),
        ...ahead.map((point) => ({ ...point, part: null, predicted: true })),
    ];
    const t0 = rows[0].t;
    const t1 = rows[rows.length - 1].t;
    const span = Math.max(1, t1 - t0);
    const plotW = Math.max(0, width - PAD.left - PAD.right);
    const plotH = height - PAD.top - PAD.bottom;
    const base = PAD.top + plotH;
    const x = (t: number) => PAD.left + ((t - t0) / span) * plotW;
    const y = (v: number) =>
        PAD.top + (1 - Math.min(Math.max(v, 0), capacity) / capacity) * plotH;
    const end = prediction[prediction.length - 1];
    const row = active === null ? null : rows[active];
    const leadColor = fullLabel ? WARN : 'var(--muted-foreground)';

    const onKeyDown = (event: KeyboardEvent<SVGSVGElement>) => {
        const last = rows.length - 1;
        const current = active ?? used.length - 1;
        const next: Record<string, number> = {
            ArrowLeft: Math.max(0, current - 1),
            ArrowRight: Math.min(last, current + 1),
            Home: 0,
            End: last,
        };

        if (event.key in next) {
            event.preventDefault();
            setActive(next[event.key]);
        } else if (event.key === 'Escape') {
            setActive(null);
        }
    };

    return (
        <figure className="flex flex-col gap-3">
            <div className="flex items-center gap-4">
                <ul className="flex flex-wrap gap-x-4 gap-y-1 type-small text-muted-foreground">
                    <Key label="Used" value={formatValue(now.v)}>
                        <span
                            className="h-0.5 w-3 rounded-full"
                            style={{ backgroundColor: SIGNAL }}
                        />
                    </Key>
                    {part && (
                        <Key
                            label={part.label}
                            value={formatValue(
                                part.points[part.points.length - 1]?.v ?? 0,
                            )}
                        >
                            <span
                                className="size-2.5 rounded-[2px] opacity-40"
                                style={{ backgroundColor: SIGNAL }}
                            />
                        </Key>
                    )}
                    {ahead.length > 0 && (
                        <Key label="Prediction">
                            <span
                                className="w-3.5 border-t-2 border-dashed"
                                style={{ borderColor: leadColor }}
                            />
                        </Key>
                    )}
                </ul>
                <figcaption className="sr-only">{title}</figcaption>
                <button
                    type="button"
                    onClick={() => setTable((value) => !value)}
                    aria-pressed={table}
                    className="ml-auto inline-flex h-7 items-center gap-1.5 rounded-md px-2 type-small text-muted-foreground hover:bg-(--hover) hover:text-foreground focus-visible:outline-2 focus-visible:outline-(--signal)"
                >
                    <Table2 aria-hidden="true" className="size-3.5" />
                    {table ? 'Chart' : 'Table'}
                </button>
            </div>

            {table ? (
                <div
                    className="overflow-auto rounded-lg border"
                    style={{ height }}
                >
                    <table className="w-full type-small tabular-nums">
                        <caption className="sr-only">{title}</caption>
                        <thead className="sticky top-0 bg-card text-left text-muted-foreground">
                            <tr className="border-b">
                                <th
                                    scope="col"
                                    className="px-3 py-2 font-medium"
                                >
                                    Time
                                </th>
                                {part && (
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-right font-medium"
                                    >
                                        {part.label}
                                    </th>
                                )}
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right font-medium"
                                >
                                    Used
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {[...rows].reverse().map((item) => (
                                <tr
                                    key={item.t}
                                    className="border-b last:border-0"
                                >
                                    <th
                                        scope="row"
                                        className="px-3 py-1.5 text-left font-normal text-muted-foreground"
                                    >
                                        {formatTooltipTime(item.t, span)}
                                        {item.predicted && ' (predicted)'}
                                    </th>
                                    {part && (
                                        <td className="px-3 py-1.5 text-right">
                                            {item.part === null
                                                ? '–'
                                                : formatValue(item.part)}
                                        </td>
                                    )}
                                    <td className="px-3 py-1.5 text-right">
                                        {formatValue(item.v)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div ref={ref} className="relative w-full" style={{ height }}>
                    {width > 0 && (
                        <svg
                            width={width}
                            height={height}
                            role="img"
                            aria-label={`${title}. Use the arrow keys to read values.`}
                            tabIndex={0}
                            className="block overflow-visible outline-none focus-visible:rounded-md focus-visible:ring-2 focus-visible:ring-(--signal)"
                            onPointerMove={(event) => {
                                const box =
                                    event.currentTarget.getBoundingClientRect();
                                setActive(
                                    nearestIndex(
                                        rows.map((item) => item.t),
                                        t0 +
                                            ((event.clientX -
                                                box.left -
                                                PAD.left) /
                                                plotW) *
                                                span,
                                    ),
                                );
                            }}
                            onPointerLeave={() => setActive(null)}
                            onBlur={() => setActive(null)}
                            onKeyDown={onKeyDown}
                        >
                            <defs>
                                <Fade
                                    id={`${id}-used`}
                                    color={SIGNAL}
                                    from={0.22}
                                />
                                <Fade
                                    id={`${id}-lead`}
                                    color={leadColor}
                                    from={0.14}
                                />
                            </defs>

                            {[0, 0.5].map((share) => (
                                <g key={share}>
                                    <line
                                        x1={PAD.left}
                                        x2={width - PAD.right}
                                        y1={y(capacity * share)}
                                        y2={y(capacity * share)}
                                        strokeDasharray={
                                            share ? '2 3' : undefined
                                        }
                                        style={{ stroke: 'var(--border)' }}
                                    />
                                    <AxisLabel y={y(capacity * share)}>
                                        {formatValue(capacity * share)}
                                    </AxisLabel>
                                </g>
                            ))}
                            {tickTimes(
                                t0,
                                t1,
                                Math.max(2, Math.floor(plotW / 110)),
                            ).map((tick) => (
                                <text
                                    key={tick}
                                    x={x(tick)}
                                    y={height - 4}
                                    textAnchor="middle"
                                    className="fill-muted-foreground text-[11px] tabular-nums"
                                >
                                    {formatTick(tick, span)}
                                </text>
                            ))}

                            <path
                                d={areaD(used, x, y, base)}
                                fill={`url(#${id}-used)`}
                            />
                            {part && (
                                <>
                                    <path
                                        d={areaD(part.points, x, y, base)}
                                        style={{
                                            fill: SIGNAL,
                                            fillOpacity: 0.2,
                                        }}
                                    />
                                    <path
                                        d={lineD(part.points, x, y)}
                                        fill="none"
                                        strokeWidth={1}
                                        style={{
                                            stroke: SIGNAL,
                                            strokeOpacity: 0.55,
                                        }}
                                    />
                                </>
                            )}
                            {ahead.length > 0 && (
                                <>
                                    <path
                                        d={areaD(prediction, x, y, base)}
                                        fill={`url(#${id}-lead)`}
                                    />
                                    <line
                                        x1={x(now.t)}
                                        x2={x(now.t)}
                                        y1={PAD.top}
                                        y2={base}
                                        strokeDasharray="2 3"
                                        style={{
                                            stroke: 'var(--border-strong)',
                                        }}
                                    />
                                    <path
                                        d={lineD(prediction, x, y)}
                                        fill="none"
                                        strokeWidth={1.75}
                                        strokeDasharray="5 4"
                                        strokeLinecap="round"
                                        style={{ stroke: leadColor }}
                                    />
                                </>
                            )}
                            <path
                                d={lineD(used, x, y)}
                                fill="none"
                                strokeWidth={1.75}
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                style={{ stroke: SIGNAL }}
                            />

                            <line
                                x1={PAD.left}
                                x2={width - PAD.right}
                                y1={y(capacity)}
                                y2={y(capacity)}
                                strokeWidth={1.25}
                                style={{ stroke: 'var(--foreground)' }}
                            />
                            <AxisLabel y={y(capacity)} strong>
                                {formatValue(capacity)}
                            </AxisLabel>
                            {fullLabel && end && (
                                <>
                                    <circle
                                        cx={x(end.t)}
                                        cy={y(end.v)}
                                        r={4}
                                        strokeWidth={1.75}
                                        style={{
                                            fill: 'var(--card)',
                                            stroke: WARN,
                                        }}
                                    />
                                    <text
                                        x={x(end.t)}
                                        y={PAD.top - 11}
                                        textAnchor="end"
                                        className="text-[11px] font-medium"
                                        style={{ fill: WARN }}
                                    >
                                        {fullLabel}
                                    </text>
                                </>
                            )}

                            {row && (
                                <g>
                                    <line
                                        x1={x(row.t)}
                                        x2={x(row.t)}
                                        y1={PAD.top}
                                        y2={base}
                                        style={{
                                            stroke: 'var(--border-strong)',
                                        }}
                                    />
                                    <circle
                                        cx={x(row.t)}
                                        cy={y(row.v)}
                                        r={3.5}
                                        strokeWidth={1.75}
                                        style={{
                                            fill: 'var(--card)',
                                            stroke: row.predicted
                                                ? leadColor
                                                : SIGNAL,
                                        }}
                                    />
                                </g>
                            )}
                        </svg>
                    )}
                    {row && (
                        <div
                            aria-live="polite"
                            className="pointer-events-none absolute top-8 z-10 w-44 rounded-lg border bg-popover px-3 py-2 type-small shadow-[0_8px_30px_rgb(0_0_0/0.10),0_1px_3px_rgb(0_0_0/0.06)] dark:border-(--border-strong) dark:shadow-[0_8px_30px_rgb(0_0_0/0.6)]"
                            style={{
                                left:
                                    x(row.t) + 196 > width
                                        ? Math.max(0, x(row.t) - 188)
                                        : x(row.t) + 12,
                            }}
                        >
                            <p className="text-muted-foreground tabular-nums">
                                {formatTooltipTime(row.t, span)}
                            </p>
                            <Read
                                label={row.predicted ? 'Predicted' : 'Used'}
                                value={formatValue(row.v)}
                            />
                            {part && row.part !== null && (
                                <Read
                                    label={part.label}
                                    value={formatValue(row.part)}
                                />
                            )}
                            <Read
                                label="Free"
                                value={formatValue(
                                    Math.max(0, capacity - row.v),
                                )}
                            />
                        </div>
                    )}
                </div>
            )}
        </figure>
    );
}

function Key({
    label,
    value,
    children,
}: {
    label: string;
    value?: string;
    children: React.ReactNode;
}) {
    return (
        <li className="inline-flex items-center gap-1.5">
            <span aria-hidden="true" className="inline-flex items-center">
                {children}
            </span>
            <span className="text-foreground">{label}</span>
            {value && <span className="tabular-nums">{value}</span>}
        </li>
    );
}

function Read({ label, value }: { label: string; value: string }) {
    return (
        <p className="flex items-center justify-between gap-3">
            <span className="truncate">{label}</span>
            <span className="font-medium tabular-nums">{value}</span>
        </p>
    );
}

function AxisLabel({
    y,
    strong = false,
    children,
}: {
    y: number;
    strong?: boolean;
    children: React.ReactNode;
}) {
    return (
        <text
            x={PAD.left - 8}
            y={y}
            dy="0.32em"
            textAnchor="end"
            className={cn(
                'text-[11px] tabular-nums',
                strong
                    ? 'fill-foreground font-medium'
                    : 'fill-muted-foreground',
            )}
        >
            {children}
        </text>
    );
}

function Fade({
    id,
    color,
    from,
}: {
    id: string;
    color: string;
    from: number;
}) {
    return (
        <linearGradient id={id} x1="0" x2="0" y1="0" y2="1">
            <stop offset="0%" style={{ stopColor: color, stopOpacity: from }} />
            <stop offset="100%" style={{ stopColor: color, stopOpacity: 0 }} />
        </linearGradient>
    );
}
