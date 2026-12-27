import { Link } from '@inertiajs/react';
import { ArrowRight, Check } from 'lucide-react';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { ProgressRing } from '@/components/progress-ring';
import { StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { formatBytes, formatDuration } from '@/lib/format';
import { cn } from '@/lib/utils';
import { cancel, confirm, goBack } from '@/routes/services/storage-move';
import { show as showStorage } from '@/routes/storage';
import { about } from './format';
import { OldCopies } from './old-copies';
import { useStorageAction } from './request';

type Move = App.Data.Storage.StorageMoveData;
type Status = App.Enums.Storage.StorageMoveStatus;

const STEPS = ['Copy', 'Last changes', 'Start'] as const;

/** Which of the three steps a move is in; 3 once it is through. */
const AT: Record<Status, number> = {
    copying: 0,
    waiting: 0,
    stopping: 1,
    finishing: 1,
    switching: 2,
    unhealthy: 2,
    reverting: 2,
    going_back: 2,
    succeeded: 3,
    cancelled: 0,
    failed: 0,
    rolled_back: 3,
};

function words(move: Move): {
    state: StatusState;
    label: string;
    line: string;
} {
    const { service, from, to } = move;

    if (move.cancelling) {
        return {
            state: 'progress',
            label: 'Cancelling',
            line: `${service} stays on ${from}.`,
        };
    }

    switch (move.status) {
        case 'copying':
            return {
                state: 'progress',
                label: 'Copying',
                line:
                    move.estimatedDowntimeSeconds === null
                        ? `${service} keeps running while its data is copied.`
                        : `${service} keeps running. It will then be down for ${about(move.estimatedDowntimeSeconds)}.`,
            };
        case 'waiting':
            return {
                state: 'warning',
                label: 'Needs approval',
                line: `${service} will be down for ${about(move.estimatedDowntimeSeconds ?? 0)}. It writes a lot, so ${move.changedBytes === null ? 'much of its data' : formatBytes(move.changedBytes)} has to be copied again while it is stopped. It keeps running until you decide.`,
            };
        case 'stopping':
            return {
                state: 'progress',
                label: 'Stopping',
                line:
                    move.estimatedDowntimeSeconds === null
                        ? `${service} stops for the last changes.`
                        : `${service} stops for the last changes, for ${about(move.estimatedDowntimeSeconds)}.`,
            };
        case 'finishing':
            return {
                state: 'progress',
                label: 'Copying the last changes',
                line: `${service} is stopped until they are over.`,
            };
        case 'switching':
            return {
                state: 'progress',
                label: 'Starting',
                line: `${service} starts on ${to}.`,
            };
        case 'reverting':
            return {
                state: 'progress',
                label: 'Starting again',
                line: `${service} starts on ${from}, where its data is unchanged.`,
            };
        case 'unhealthy':
            return {
                state: 'failed',
                label: 'Doesn’t start',
                line:
                    move.message ??
                    `${service} didn’t become healthy on ${to}. Its data on ${from} is from before the switch.`,
            };
        case 'going_back':
            return {
                state: 'progress',
                label: 'Going back',
                line: `${service} starts on ${from} again.`,
            };
        case 'succeeded':
            if (move.lost !== null) {
                return {
                    state: 'warning',
                    label: 'Storage missing',
                    line: `${service} was moved to ${to}. ${move.lost}, so ${service} waits for it. The old copy on ${from} is from before the move. Keep it until ${to} is back.`,
                };
            }

            return {
                state: 'active',
                label: 'Moved',
                line:
                    move.downtimeSeconds === null
                        ? `${service} runs on ${to}.`
                        : `${service} runs on ${to}. It was down for ${formatDuration(move.downtimeSeconds)}.`,
            };
        case 'rolled_back':
            return {
                state: 'idle',
                label: 'Went back',
                line: `${service} runs on ${from} again.`,
            };
        case 'cancelled':
            return {
                state: 'idle',
                label: 'Cancelled',
                line: `${service} stayed on ${from}.`,
            };
        case 'failed':
            return {
                state: 'failed',
                label: 'Not moved',
                line: [move.message, `${service} still runs on ${from}.`]
                    .filter(Boolean)
                    .join(' '),
            };
    }
}

/**
 * A move of a service's data (D170): from picture to picture, the three
 * steps it goes through, how far the copy is, and the one thing you can do
 * about it now.
 */
export function StorageMovePanel({
    move,
    linked = false,
    canDeleteCopies = false,
}: {
    move: Move;
    /** Link to the service (outside its own settings). */
    linked?: boolean;
    canDeleteCopies?: boolean;
}) {
    const { busy, run } = useStorageAction();
    const { state, label, line } = words(move);
    const at = AT[move.status];
    const running = state === 'progress';
    const copied = move.volumes.reduce(
        (sum, volume) => sum + (volume.copiedBytes ?? 0),
        0,
    );
    const total = move.volumes.reduce(
        (sum, volume) => sum + (volume.totalBytes ?? volume.bytes ?? 0),
        0,
    );
    const args = { serviceInstance: move.instanceId, storageMove: move.id };

    return (
        <article
            aria-label={`Moving ${move.service} to ${move.to}`}
            className="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 border-b bg-recessed px-4 pt-3 pb-4">
                <Place
                    name={move.from}
                    type={move.fromType}
                    device={move.device.kind}
                    dimmed={move.status === 'succeeded'}
                />
                <span className="flex size-8 items-center justify-center rounded-full border bg-card">
                    {running ? (
                        <ProgressRing size={16} />
                    ) : (
                        <ArrowRight
                            aria-hidden="true"
                            className="size-4 text-muted-foreground"
                        />
                    )}
                </span>
                <Place
                    name={move.to}
                    type={move.toType}
                    device={move.device.kind}
                    dimmed={
                        move.lost !== null ||
                        [
                            'failed',
                            'cancelled',
                            'rolled_back',
                            'reverting',
                        ].includes(move.status)
                    }
                />
            </div>
            <div className="flex flex-col gap-4 p-5">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                    <div className="flex min-w-0 flex-1 basis-60 flex-col gap-1.5">
                        <div className="flex flex-wrap items-center gap-2.5">
                            {linked && (
                                <Link
                                    href={move.href}
                                    className="rounded-sm type-heading hover:underline hover:underline-offset-4"
                                >
                                    {move.service}
                                </Link>
                            )}
                            <StatusPill state={state} label={label} />
                            {move.startedAt && running && (
                                <span className="type-small text-muted-foreground">
                                    Started <TimeAgo value={move.startedAt} />
                                </span>
                            )}
                        </div>
                        <p
                            aria-live="polite"
                            className="max-w-[65ch] type-body text-muted-foreground"
                        >
                            {line}
                        </p>
                    </div>
                    {move.lost !== null && move.toId !== null && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={showStorage(move.toId)}>
                                Open {move.to}
                            </Link>
                        </Button>
                    )}
                    {move.canConfirm && (
                        <Button
                            size="sm"
                            disabled={busy}
                            onClick={() => run(confirm(args))}
                        >
                            Stop and move
                        </Button>
                    )}
                    {move.canCancel && (
                        <ConfirmPopover
                            title="Cancel the move?"
                            consequence={`${move.service} stays on ${move.from}. What was copied so far is deleted.`}
                            confirmLabel="Cancel move"
                            cancelLabel="Keep moving"
                            onConfirm={() => run(cancel(args))}
                        >
                            <Button size="sm" variant="outline" disabled={busy}>
                                Cancel
                            </Button>
                        </ConfirmPopover>
                    )}
                    {move.canGoBack && (
                        <ConfirmPopover
                            title={`Go back to ${move.from}?`}
                            consequence={`${move.service} starts with its data from before the switch. Anything it wrote on ${move.to} stays there as an old copy.`}
                            confirmLabel="Go back"
                            onConfirm={() => run(goBack(args))}
                        >
                            <Button size="sm" disabled={busy}>
                                Go back to {move.from}
                            </Button>
                        </ConfirmPopover>
                    )}
                </div>
                {at < 3 && !['failed', 'cancelled'].includes(move.status) && (
                    <div className="flex flex-col gap-2">
                        <ol className="grid grid-cols-3 gap-1.5">
                            {STEPS.map((step, index) => (
                                <li
                                    key={step}
                                    aria-current={
                                        index === at ? 'step' : undefined
                                    }
                                    className="flex min-w-0 flex-col gap-2"
                                >
                                    <span
                                        aria-hidden="true"
                                        className="h-1.5 overflow-hidden rounded-full bg-border"
                                    >
                                        <span
                                            className={cn(
                                                'block h-full rounded-full bg-foreground transition-[width] duration-slow',
                                                index === at &&
                                                    move.percent === null &&
                                                    running &&
                                                    'motion-safe:animate-[wake-bar_1.6s_ease-in-out_infinite] motion-reduce:opacity-35',
                                            )}
                                            style={{
                                                width:
                                                    index < at
                                                        ? '100%'
                                                        : index > at
                                                          ? '0%'
                                                          : `${move.percent ?? 30}%`,
                                            }}
                                        />
                                    </span>
                                    <span
                                        className={cn(
                                            'flex items-center gap-1 truncate type-small',
                                            index === at
                                                ? 'text-foreground'
                                                : 'text-muted-foreground',
                                        )}
                                    >
                                        {index < at && (
                                            <Check
                                                aria-label="Done:"
                                                className="size-3.5 shrink-0"
                                            />
                                        )}
                                        {step}
                                    </span>
                                </li>
                            ))}
                        </ol>
                        {move.percent !== null && total > 0 && (
                            <p className="type-small text-muted-foreground tabular-nums">
                                {formatBytes(Math.min(copied, total))} of{' '}
                                {formatBytes(total)}
                            </p>
                        )}
                    </div>
                )}
                {move.copies.length > 0 && !running && (
                    <div className="flex flex-col gap-2.5">
                        {move.status === 'succeeded' && move.lost === null && (
                            <p className="type-small text-muted-foreground">
                                The old copy on {move.from} still takes space.
                                Delete it once everything works.
                            </p>
                        )}
                        <OldCopies
                            copies={move.copies}
                            canDelete={canDeleteCopies}
                        />
                    </div>
                )}
            </div>
        </article>
    );
}

function Place({
    name,
    type,
    device,
    dimmed,
}: {
    name: string;
    type: App.Enums.Storage.StorageType;
    device: App.Enums.DeviceKind;
    dimmed: boolean;
}) {
    return (
        <span
            className={cn(
                'flex min-w-0 flex-col items-center transition-opacity duration-base',
                dimmed && 'opacity-50',
            )}
        >
            <StorageImage
                type={type}
                server={device}
                status={dimmed ? 'offline' : 'online'}
                size={128}
                className="max-w-full"
            />
            <span className="max-w-full truncate type-label">{name}</span>
        </span>
    );
}
