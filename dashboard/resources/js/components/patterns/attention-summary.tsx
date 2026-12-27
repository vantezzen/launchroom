import { Link } from '@inertiajs/react';
import {
    ChevronDown,
    ChevronRight,
    CircleX,
    Info,
    TriangleAlert,
} from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type Tone = 'error' | 'warning' | 'info';

const TONE = {
    error: { icon: CircleX, className: 'text-status-error', sr: 'Error: ' },
    warning: {
        icon: TriangleAlert,
        className: 'text-status-progress',
        sr: 'Warning: ',
    },
    info: { icon: Info, className: 'text-muted-foreground', sr: '' },
} as const;

export type AttentionItem = {
    /** Stable React key. */
    id: string;
    tone: Tone;
    /** What needs the reader, with a name they recognise: "web in acme-store failed to deploy". */
    title: ReactNode;
    /** One line: the cause or how old it is. */
    detail?: ReactNode;
    /** The one fix, right-aligned (a small button or link). */
    action?: ReactNode;
    /** Makes the row a link to where the problem is shown (only without `action`). */
    href?: string;
};

type AttentionSummaryProps = {
    /** The group's name: "Needs attention". */
    title: string;
    /** The most urgent first; the component shows the first `limit`. */
    items: AttentionItem[];
    /** All there are, when `items` is only the first page (server-side cap). Defaults to `items.length`. */
    total?: number;
    /** Rows before the rest folds away. */
    limit?: number;
    /**
     * Where the rest lives ("63 more in Activity"). Without it the rest
     * opens in place with "Show all 12", so `items` must then hold them all.
     */
    more?: { href: string; label?: string };
    /** One line under the title, for the healthy part: "11 of 12 backed up". */
    summary?: ReactNode;
    className?: string;
};

/**
 * Attention first, as rows (design-system §13.3): a count in the heading,
 * the top three problems with the name the reader knows and their one fix,
 * then one row for the rest: a link where they're listed in full, or
 * "Show all" in place. Nothing renders while nothing needs the reader.
 */
export function AttentionSummary({
    title,
    items,
    total = items.length,
    limit = 3,
    more,
    summary,
    className,
}: AttentionSummaryProps) {
    const [expanded, setExpanded] = useState(false);
    const headingId = useId();

    if (total === 0) {
        return null;
    }

    const shown = expanded ? items : items.slice(0, limit);
    const hidden = total - shown.length;

    return (
        <section
            aria-labelledby={headingId}
            className={cn(
                'overflow-hidden rounded-xl border bg-card shadow-card',
                className,
            )}
        >
            <header className="flex flex-col gap-0.5 px-4 pt-3.5 pb-3 sm:px-5">
                <h2
                    id={headingId}
                    className="flex items-baseline gap-2 type-heading"
                >
                    {title}
                    <span className="type-label text-muted-foreground tabular-nums">
                        {total}
                    </span>
                </h2>
                {summary && (
                    <p className="type-small text-muted-foreground">
                        {summary}
                    </p>
                )}
            </header>
            <ul className="flex flex-col border-t">
                {shown.map((item) => (
                    <li key={item.id} className="border-b last:border-b-0">
                        <AttentionRow item={item} />
                    </li>
                ))}
            </ul>
            {hidden > 0 && (more || !expanded) && (
                <MoreRow
                    hidden={hidden}
                    total={total}
                    more={more}
                    onExpand={() => setExpanded(true)}
                />
            )}
        </section>
    );
}

function AttentionRow({ item }: { item: AttentionItem }) {
    const tone = TONE[item.tone];
    const Icon = tone.icon;
    const body = (
        <>
            <Icon
                aria-hidden="true"
                className={cn('mt-0.5 size-4 shrink-0', tone.className)}
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body font-medium [overflow-wrap:anywhere] text-foreground">
                    {tone.sr && <span className="sr-only">{tone.sr}</span>}
                    {item.title}
                </span>
                {item.detail && (
                    <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {item.detail}
                    </span>
                )}
            </span>
        </>
    );
    const row = 'flex min-h-12 items-start gap-3 px-4 py-3 sm:px-5';

    if (item.action) {
        return (
            <div
                className={cn(row, 'flex-wrap sm:flex-nowrap sm:items-center')}
            >
                <span className="flex min-w-0 flex-1 items-start gap-3">
                    {body}
                </span>
                <span className="ml-7 shrink-0 sm:ml-0">{item.action}</span>
            </div>
        );
    }

    if (item.href) {
        return (
            <Link
                href={item.href}
                className={cn(
                    row,
                    'transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none',
                )}
            >
                {body}
                <ChevronRight
                    aria-hidden="true"
                    className="mt-0.5 size-4 shrink-0 text-faint"
                />
            </Link>
        );
    }

    return <div className={row}>{body}</div>;
}

function MoreRow({
    hidden,
    total,
    more,
    onExpand,
}: {
    hidden: number;
    total: number;
    more?: { href: string; label?: string };
    onExpand: () => void;
}) {
    const classes =
        'flex h-11 w-full items-center gap-2 border-t px-4 type-label text-muted-foreground transition-colors duration-fast hover:bg-hover hover:text-foreground focus-visible:bg-hover focus-visible:outline-none sm:px-5';

    if (more) {
        return (
            <Link href={more.href} className={classes}>
                <span className="flex-1">{more.label ?? `${hidden} more`}</span>
                <ChevronRight
                    aria-hidden="true"
                    className="size-4 text-faint"
                />
            </Link>
        );
    }

    return (
        <button type="button" onClick={onExpand} className={classes}>
            <span className="flex-1 text-left">Show all {total}</span>
            <ChevronDown aria-hidden="true" className="size-4 text-faint" />
        </button>
    );
}
