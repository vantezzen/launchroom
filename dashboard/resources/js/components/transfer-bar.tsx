import type { ReactNode } from 'react';
import { Progress } from '@/components/ui/progress';
import { formatBytes, formatEstimate } from '@/lib/format';
import { cn } from '@/lib/utils';

export type TransferState =
    | 'pending'
    | 'running'
    | 'done'
    | 'failed'
    | 'waiting';

/**
 * Seconds left, from how long the copy has run and how far it got. No rate
 * on screen (it jumps around); only a rounded range once there's enough to
 * go on (2 % and 20 s in), else null.
 */
export function transferEstimate(
    copied: number,
    expected: number | null,
    startedAt: string | null,
    now: number = Date.now(),
): number | null {
    if (!expected || !startedAt || copied <= 0 || copied >= expected) {
        return null;
    }

    const elapsed = (now - new Date(startedAt).getTime()) / 1000;

    if (elapsed < 20 || copied / expected < 0.02) {
        return null;
    }

    return (elapsed * (expected - copied)) / copied;
}

/**
 * One data copy as a bar (docs/notes 04 §5): name left, "6.1 of 14 GB"
 * and the estimate right, the bar under them. A copy without a known size
 * shows what moved so far and no bar fill beyond it. Resumes from the last
 * checkpoint, so the bar never jumps back. The fill is neutral while it
 * runs and when it stopped (the failure is said in the row, not by a red
 * bar); only a finished copy turns green, with the word "Copied".
 */
export function TransferBar({
    label,
    copied,
    expected,
    state,
    startedAt = null,
    detail,
    className,
}: {
    /** What is copied: a database name, mono where the caller wants it. */
    label: ReactNode;
    copied: number;
    /** Bytes expected; null when the source didn't say. */
    expected: number | null;
    state: TransferState;
    startedAt?: string | null;
    /** A line under the bar: the cause on failure, the source on done. */
    detail?: ReactNode;
    className?: string;
}) {
    const percent =
        state === 'done'
            ? 100
            : expected && expected > 0
              ? Math.min(100, (copied / expected) * 100)
              : 0;
    const estimate =
        state === 'running'
            ? transferEstimate(copied, expected, startedAt)
            : null;
    const amount =
        state === 'done'
            ? formatBytes(expected ?? copied)
            : expected
              ? `${formatBytes(copied)} of ${formatBytes(expected)}`
              : copied > 0
                ? `${formatBytes(copied)} so far`
                : null;
    const right =
        state === 'running'
            ? estimate !== null
                ? `${formatEstimate(estimate)} left`
                : 'Estimating'
            : state === 'waiting'
              ? 'Waiting'
              : state === 'pending'
                ? 'Up next'
                : state === 'failed' && percent < 100
                  ? 'Stopped'
                  : 'Copied';

    return (
        <div className={cn('flex min-w-0 flex-col gap-2', className)}>
            <div className="flex min-w-0 flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-3">
                <span className="min-w-0 truncate type-label">{label}</span>
                <span className="flex shrink-0 items-baseline gap-2 type-small text-muted-foreground tabular-nums">
                    {amount && (
                        <span className="text-foreground">{amount}</span>
                    )}
                    <span>{right}</span>
                </span>
            </div>
            <Progress
                value={percent}
                tone={state === 'done' ? 'ok' : 'default'}
                aria-label={`${typeof label === 'string' ? label : 'Copy'}: ${amount ?? right}`}
            />
            {detail && (
                <p className="type-small text-muted-foreground">{detail}</p>
            )}
        </div>
    );
}
