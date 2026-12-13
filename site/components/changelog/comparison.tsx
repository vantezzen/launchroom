import { ArrowDown, ArrowUp, Minus } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** One measured metric, before and after a change. */
export type ComparisonRow = {
    label: string;
    before: number;
    after: number;
    /** Shown after each value: "MB", "ms", "s", "queries". "%" and "×" stick to the number. */
    unit?: string;
    /** Whether a smaller value is the improvement (memory, time, size). Default true. */
    lowerIsBetter?: boolean;
    /** 36000 as "36K". */
    compact?: boolean;
    /** Fraction digits shown. Default 1. */
    decimals?: number;
};

function formatter(row: ComparisonRow) {
    return new Intl.NumberFormat('en-US', {
        maximumFractionDigits: row.decimals ?? 1,
        notation: row.compact ? 'compact' : 'standard',
    });
}

function withUnit(text: string, unit?: string): string {
    if (!unit) return text;
    return unit === '%' || unit === '×' ? `${text}${unit}` : `${text} ${unit}`;
}

function describe(row: ComparisonRow) {
    const fmt = formatter(row);
    const diff = row.after - row.before;
    const lowerIsBetter = row.lowerIsBetter ?? true;
    const outcome: 'better' | 'worse' | 'same' = diff === 0 ? 'same' : diff < 0 === lowerIsBetter ? 'better' : 'worse';
    const percent = row.before === 0 ? null : Math.round((Math.abs(diff) / row.before) * 100);
    const words =
        diff === 0
            ? 'no change'
            : percent === null
              ? diff < 0
                  ? 'less'
                  : 'more'
              : `${percent} % ${diff < 0 ? 'less' : 'more'}`;
    // U+2212 minus: the typographic sign, read as "minus" by screen readers.
    const number =
        diff === 0
            ? withUnit('0', row.unit)
            : `${diff < 0 ? '−' : '+'}${withUnit(fmt.format(Math.abs(diff)), row.unit)}`;
    return {
        before: withUnit(fmt.format(row.before), row.unit),
        after: withUnit(fmt.format(row.after), row.unit),
        outcome,
        words,
        number,
        direction: diff < 0 ? ('down' as const) : diff > 0 ? ('up' as const) : ('none' as const),
    };
}

function Bar({ label, value, share, strong }: { label: string; value: string; share: number; strong: boolean }) {
    return (
        <div className="grid grid-cols-[52px_minmax(0,1fr)] items-center gap-3 sm:grid-cols-[64px_minmax(0,1fr)]">
            <span className="type-small text-muted-foreground">{label}</span>
            <span className="flex min-w-0 items-center gap-2.5">
                <span
                    className={cn('h-5 shrink-0 rounded-[4px]', strong ? 'bg-foreground' : 'bg-faint/40')}
                    // At least a sliver, so a value near zero still shows where it is.
                    style={{ width: `max(4px, calc((100% - 92px) * ${share}))` }}
                />
                <span
                    className={cn(
                        'font-mono text-[13px] whitespace-nowrap tabular-nums',
                        strong ? 'text-foreground' : 'text-muted-foreground',
                    )}
                >
                    {value}
                </span>
            </span>
        </div>
    );
}

/**
 * A before/after chart for measured values: per metric two horizontal bars on
 * the metric's own scale, the values with their unit, and the change in words
 * and as a number. Colour only marks the outcome (better in green, worse in
 * red), always next to an arrow and the words. Screen readers get a table.
 *
 * ```mdx
 * <Comparison
 *   title="Security evaluation of a team with 36,000 findings"
 *   rows={[{ label: 'Peak memory', before: 463, after: 85, unit: 'MB' }]}
 *   caption="Measured on the development setup."
 * />
 * ```
 */
export function Comparison({
    title,
    rows,
    beforeLabel = 'Before',
    afterLabel = 'After',
    caption,
    className,
}: {
    title?: string;
    rows: ComparisonRow[];
    beforeLabel?: string;
    afterLabel?: string;
    caption?: ReactNode;
    className?: string;
}) {
    const described = rows.map((row) => ({ row, ...describe(row) }));

    return (
        <figure
            className={cn('not-prose my-8 rounded-card border border-border bg-card p-5 shadow-card sm:p-6', className)}
        >
            <div className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-2">
                {title ? <p className="type-heading text-foreground">{title}</p> : <span />}
                <div aria-hidden="true" className="flex items-center gap-4 type-small text-muted-foreground">
                    <span className="inline-flex items-center gap-1.5">
                        <span className="size-2.5 rounded-[3px] bg-faint/40" />
                        {beforeLabel}
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span className="size-2.5 rounded-[3px] bg-foreground" />
                        {afterLabel}
                    </span>
                </div>
            </div>

            <div aria-hidden="true" className="mt-5 flex flex-col divide-y divide-border">
                {described.map(({ row, before, after, outcome, words, number, direction }) => {
                    const max = Math.max(row.before, row.after) || 1;
                    const Icon = direction === 'down' ? ArrowDown : direction === 'up' ? ArrowUp : Minus;
                    return (
                        <div key={row.label} className="flex flex-col gap-2.5 py-4 first:pt-0 last:pb-0">
                            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <span className="text-sm font-medium text-foreground">{row.label}</span>
                                <span
                                    className={cn(
                                        'inline-flex items-center gap-1 text-[13px] font-medium tabular-nums',
                                        outcome === 'better' && 'text-status-ok',
                                        outcome === 'worse' && 'text-status-error',
                                        outcome === 'same' && 'text-muted-foreground',
                                    )}
                                >
                                    <Icon className="size-3.5" />
                                    {words}
                                    <span className="font-normal text-muted-foreground">({number})</span>
                                </span>
                            </div>
                            <Bar label={beforeLabel} value={before} share={row.before / max} strong={false} />
                            <Bar label={afterLabel} value={after} share={row.after / max} strong />
                        </div>
                    );
                })}
            </div>

            <table className="sr-only">
                {title ? <caption>{title}</caption> : null}
                <thead>
                    <tr>
                        <th scope="col">Metric</th>
                        <th scope="col">{beforeLabel}</th>
                        <th scope="col">{afterLabel}</th>
                        <th scope="col">Change</th>
                    </tr>
                </thead>
                <tbody>
                    {described.map(({ row, before, after, words, number, outcome }) => (
                        <tr key={row.label}>
                            <th scope="row">{row.label}</th>
                            <td>{before}</td>
                            <td>{after}</td>
                            <td>
                                {words}, {number}
                                {outcome === 'same' ? '' : outcome === 'better' ? ', an improvement' : ', a regression'}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>

            {caption ? <figcaption className="mt-5 type-small text-muted-foreground">{caption}</figcaption> : null}
        </figure>
    );
}
