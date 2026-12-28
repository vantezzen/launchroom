import { ChevronDown, ChevronRight } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Section } from '@/components/patterns/section';
import { StepMarker } from '@/components/steps/step-marker';
import { cn } from '@/lib/utils';

export type GuidedStepStatus = 'done' | 'pending' | 'skipped';

/**
 * A step of a guided checklist (get started, recovery, the move checklist;
 * direction §9.12):
 * collapsed it's one row (marker, title, result) that opens on click; the
 * open step is the one card with a ring and its body. A skipped step keeps
 * a muted title and a "Skipped" chip, never a check or a number. `grouped`
 * draws it as a row of a `StepGroup`, which opens in place and closes again.
 */
export function StepCard({
    id,
    status,
    number,
    title,
    line,
    aside,
    open,
    onOpen,
    onClose,
    icon,
    grouped = false,
    children,
}: {
    id: string;
    status: GuidedStepStatus;
    number: number;
    title: string;
    /** One line under the title: the result when done, the ask when open. */
    line?: ReactNode;
    /** Right side of the collapsed row (a device, logos, a chip). */
    aside?: ReactNode;
    open: boolean;
    onOpen: () => void;
    /** Makes the open step's header close it again. */
    onClose?: () => void;
    /** Marker for steps without an order, instead of the number. */
    icon?: LucideIcon;
    grouped?: boolean;
    children: ReactNode;
}) {
    const headingId = `step-${id}`;
    const marker = status === 'pending' ? 'todo' : status;

    if (!open) {
        return (
            <li>
                <button
                    type="button"
                    onClick={onOpen}
                    aria-labelledby={headingId}
                    aria-expanded={false}
                    className={cn(
                        'group flex w-full items-center gap-4 px-5 py-4 text-left transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none',
                        grouped
                            ? 'hover:bg-hover focus-visible:ring-inset'
                            : 'rounded-xl border bg-card shadow-card hover:border-border-strong focus-visible:ring-offset-2',
                    )}
                >
                    <StepMarker status={marker} number={number} icon={icon} />
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span className="flex min-w-0 items-center gap-2">
                            <span
                                id={headingId}
                                className={cn(
                                    'type-body font-medium sm:truncate',
                                    status !== 'done' &&
                                        'text-muted-foreground',
                                )}
                            >
                                {title}
                            </span>
                            {status === 'skipped' && <SkippedChip />}
                        </span>
                        {line && (
                            <span className="type-small text-muted-foreground sm:truncate">
                                {line}
                            </span>
                        )}
                    </span>
                    {aside && (
                        <span className="hidden shrink-0 sm:block">
                            {aside}
                        </span>
                    )}
                    <ChevronRight
                        aria-hidden="true"
                        className="size-4 shrink-0 text-faint transition-transform duration-fast group-hover:translate-x-0.5"
                    />
                </button>
            </li>
        );
    }

    return (
        <li
            aria-labelledby={headingId}
            className={cn(
                'relative flex flex-col gap-6 px-5 py-5 motion-safe:animate-enter',
                !grouped &&
                    'rounded-xl border border-foreground bg-card shadow-[0_0_0_0.5px_var(--foreground)] sm:px-6 sm:py-6',
            )}
        >
            <div className="flex items-start gap-4">
                <StepMarker status={marker} number={number} icon={icon} />
                <div className="flex min-w-0 flex-1 flex-col gap-1 pt-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 id={headingId} className="type-heading">
                            {title}
                        </h2>
                        {status === 'skipped' && <SkippedChip />}
                    </div>
                    {line && (
                        <p className="type-body text-muted-foreground">
                            {line}
                        </p>
                    )}
                </div>
                {onClose && (
                    <button
                        type="button"
                        onClick={onClose}
                        aria-expanded
                        aria-label={`Close ${title}`}
                        className="-mt-1 -mr-2.5 flex size-9 shrink-0 items-center justify-center rounded-lg text-faint transition-colors duration-fast after:absolute after:inset-x-0 after:top-0 after:h-16 hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                    >
                        <ChevronDown aria-hidden="true" className="size-4" />
                    </button>
                )}
            </div>
            <div className="relative flex min-w-0 flex-col gap-5 sm:pl-12">
                {children}
            </div>
        </li>
    );
}

/** Steps that belong together as rows of one card (`StepCard grouped`). */
export function StepGroup({
    title,
    description,
    children,
}: {
    title?: string;
    description?: string;
    children: ReactNode;
}) {
    return (
        <Section title={title} description={description}>
            <ol className="divide-y overflow-hidden rounded-xl border bg-card shadow-card">
                {children}
            </ol>
        </Section>
    );
}

/** A skipped step is neither done nor to do (D109): the word says so. */
function SkippedChip() {
    return (
        <span className="shrink-0 rounded-full border border-dashed border-border-strong px-2 py-0.5 type-small text-muted-foreground">
            Skipped
        </span>
    );
}

/** Done/total as a ring, monochrome (get started and recovery heroes). */
export function DoneRing({
    done,
    total,
    size = 76,
}: {
    done: number;
    total: number;
    size?: number;
}) {
    const stroke = 6;
    const radius = (size - stroke) / 2;
    const circumference = 2 * Math.PI * radius;
    const share = total > 0 ? done / total : 0;

    return (
        <div
            role="img"
            aria-label={`${done} of ${total} steps done`}
            className="relative shrink-0"
            style={{ width: size, height: size }}
        >
            <svg
                viewBox={`0 0 ${size} ${size}`}
                className="size-full -rotate-90"
                aria-hidden="true"
            >
                <circle
                    cx={size / 2}
                    cy={size / 2}
                    r={radius}
                    fill="none"
                    stroke="var(--border)"
                    strokeWidth={stroke}
                />
                {share > 0 && (
                    <circle
                        cx={size / 2}
                        cy={size / 2}
                        r={radius}
                        fill="none"
                        stroke="var(--foreground)"
                        strokeWidth={stroke}
                        strokeLinecap="round"
                        strokeDasharray={`${share * circumference} ${circumference}`}
                        className="motion-safe:transition-[stroke-dasharray] motion-safe:duration-slow"
                    />
                )}
            </svg>
            <span className="absolute inset-0 flex items-center justify-center type-heading tabular-nums">
                {done}/{total}
            </span>
        </div>
    );
}
