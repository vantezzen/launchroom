import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * One number with what it measures: `<Stat value="5.4×" label="less memory at peak" />`.
 * Put several in `<Stats>` to show them side by side.
 */
export function Stat({ value, label, className }: { value: string; label: string; className?: string }) {
    return (
        <div
            className={cn(
                'not-prose flex flex-col gap-1.5 rounded-card border border-border bg-card p-5 shadow-card [:not(.lr-stats)>&]:my-8',
                className,
            )}
        >
            <span className="text-[2.5rem] leading-none font-semibold tracking-[-0.04em] text-foreground tabular-nums">
                {value}
            </span>
            <span className="text-sm text-muted-foreground">{label}</span>
        </div>
    );
}

export function Stats({ children }: { children: ReactNode }) {
    return <div className="lr-stats not-prose my-8 grid gap-3 sm:grid-cols-3">{children}</div>;
}
