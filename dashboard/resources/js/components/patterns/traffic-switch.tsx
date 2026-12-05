import { ArrowDown, ArrowRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { StatusPill } from '@/components/status';
import { cn } from '@/lib/utils';

export type TrafficSide = {
    /** A 32 px logo tile. */
    media: ReactNode;
    name: string;
    /** Where this side answers today, mono: the generated address. */
    address?: string | null;
    /** A quiet line for the side that doesn't serve yet: "Checked 2 min ago". */
    note?: ReactNode;
};

/**
 * Who serves a hostname now (docs/notes 04 §8, PlanetScale's switch): the
 * old platform and launchroom as two boxes, an arrow for the way traffic
 * moves, and a "Serves app.example.com" pill on the side that answers. The
 * sentence under it ("Railway serves app.example.com.") is the caller's.
 * Side by side from `sm`, stacked on phones.
 */
export function TrafficSwitch({
    hostname,
    from,
    to,
    serving,
    arrowLabel,
    className,
}: {
    hostname: string;
    from: TrafficSide;
    to: TrafficSide;
    serving: 'from' | 'to';
    /** Words on the arrow: "Switch with DNS". */
    arrowLabel?: string;
    className?: string;
}) {
    return (
        <div
            role="group"
            aria-label={`${serving === 'from' ? from.name : to.name} serves ${hostname}`}
            className={cn(
                'grid items-stretch gap-2 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:gap-3',
                className,
            )}
        >
            <Box side={from} hostname={hostname} serving={serving === 'from'} />
            <div
                aria-hidden="true"
                className="flex items-center justify-center gap-2 py-1 text-faint sm:flex-col sm:px-1 sm:py-0"
            >
                <ArrowRight className="hidden size-4 sm:block" />
                <ArrowDown className="size-4 sm:hidden" />
                {arrowLabel && (
                    <span className="type-small text-muted-foreground sm:max-w-24 sm:text-center">
                        {arrowLabel}
                    </span>
                )}
            </div>
            <Box side={to} hostname={hostname} serving={serving === 'to'} />
        </div>
    );
}

function Box({
    side,
    hostname,
    serving,
}: {
    side: TrafficSide;
    hostname: string;
    serving: boolean;
}) {
    return (
        <div
            className={cn(
                'flex min-w-0 flex-col gap-3 rounded-xl border bg-card p-4 transition-[border-color] duration-base',
                serving ? 'border-border-strong shadow-card' : 'bg-recessed',
            )}
        >
            <div className="flex min-w-0 items-center gap-3">
                {side.media}
                <span className="flex min-w-0 flex-col">
                    <span className="truncate type-label">{side.name}</span>
                    {side.address && (
                        <span
                            className="truncate type-mono-small text-muted-foreground"
                            title={side.address}
                        >
                            {side.address}
                        </span>
                    )}
                </span>
            </div>
            {serving ? (
                <StatusPill
                    state="active"
                    label={`Serves ${hostname}`}
                    className="self-start"
                />
            ) : (
                side.note && (
                    <span className="type-small text-muted-foreground">
                        {side.note}
                    </span>
                )
            )}
        </div>
    );
}
