import { Link } from '@inertiajs/react';
import { ArrowRight, Check } from 'lucide-react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { ProgressRing } from '@/components/progress-ring';
import { StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { cancel, confirmOff, retry } from '@/routes/server-moves';
import { retry as retryItem } from '@/routes/server-moves/items';
import { close } from '@/routes/storage-takeovers';
import { useStorageAction } from './request';

type Move = App.Data.Moves.HandoverData;
type Item = App.Data.Moves.ServerMoveItemData;
type Phase = App.Enums.Moves.HandoverPhase;

const DISK_STEPS = ['Stop', 'Detach', 'Attach', 'Start'] as const;
const SERVICE_STEPS = ['Stop', 'Switch', 'Start'] as const;

/** Which step a move is in, by whether a disk has to be carried. */
export function stepOf(phase: Phase, disk: boolean): number {
    const at: Record<Phase, number> = disk
        ? {
              preparing: 0,
              stopping: 0,
              releasing: 1,
              attaching: 2,
              checking: 2,
              starting: 3,
              returning: 0,
              ended: 4,
          }
        : {
              preparing: 0,
              stopping: 0,
              releasing: 1,
              attaching: 1,
              checking: 1,
              starting: 2,
              returning: 0,
              ended: 3,
          };

    return at[phase];
}

export function handoverWords(move: Move): {
    state: StatusState;
    label: string;
    line: string;
} {
    const { storage, source, target } = move;
    const disk = move.scope === 'storage';
    const failed = move.items.filter((item) => item.status === 'failed');
    const names = listNames(failed.map((item) => item.service));

    if (move.error !== null) {
        return { state: 'failed', label: 'Stopped', line: move.error };
    }

    if (move.asksOff) {
        return {
            state: 'warning',
            label: 'Needs approval',
            line: `${source} doesn’t answer, so launchroom can’t tell whether it still uses ${disk ? storage : 'the data'}.`,
        };
    }

    switch (move.phase) {
        case 'preparing':
            return failed.length > 0
                ? {
                      state: 'failed',
                      label: 'Not ready',
                      line: `${names} couldn’t be prepared. Everything still runs on ${source}.`,
                  }
                : {
                      state: 'progress',
                      label: 'Preparing',
                      line: `Everything still runs on ${source} until ${target} is ready.`,
                  };
        case 'stopping':
            return {
                state: 'progress',
                label: 'Stopping',
                line: `The services on ${source} stop.`,
            };
        case 'releasing':
            return {
                state: 'progress',
                label: disk ? 'Letting go' : 'Switching',
                line: disk
                    ? `${source} disconnects ${storage}. Don’t detach it yet.`
                    : `Waiting until ${source} no longer uses the data.`,
            };
        case 'attaching':
            return {
                state: 'warning',
                label: `Waiting for ${storage} on ${target}`,
                line: move.sourceOff
                    ? `Detach ${storage} from ${source} at your provider and attach it to ${target}. Keep ${source} off until it is detached.`
                    : `${storage} is safe to detach. Detach it from ${source} at your provider and attach it to ${target}.`,
            };
        case 'checking':
            return {
                state: 'progress',
                label: disk ? `Found on ${target}` : 'Switching',
                line: disk
                    ? 'launchroom checks that every service’s data is there.'
                    : `The data is given to ${target}.`,
            };
        case 'starting':
            return failed.length > 0
                ? {
                      state: 'failed',
                      label: 'Doesn’t start',
                      line: `${names} didn’t start on ${target}. The data is there and unchanged.${disk ? ` To go back, move ${storage} to ${source} again.` : ''}`,
                  }
                : {
                      state: 'progress',
                      label: 'Starting',
                      line: move.waitsForSource
                          ? `Waiting to make sure ${source} has stopped. This takes up to 3 minutes.`
                          : `The services start on ${target}.`,
                  };
        case 'returning':
            return {
                state: 'progress',
                label: 'Going back',
                line: disk
                    ? `Everything starts on ${source} again once ${storage} is attached there.`
                    : `Everything starts on ${source} again.`,
            };
        case 'ended':
            return move.status === 'cancelled'
                ? {
                      state: 'idle',
                      label: 'Cancelled',
                      line: disk
                          ? `Everything stays on ${source}. If you have detached ${storage}, attach it there again.`
                          : `Everything stays on ${source}.`,
                  }
                : {
                      state: 'active',
                      label: 'Moved',
                      line: disk
                          ? `${storage} and its services are on ${target}.`
                          : `It runs on ${target}.`,
                  };
    }
}

/**
 * A move to another server that copies nothing (D170, docs/14 §13.8): from
 * server to server, the steps, and the one thing a person has to do now.
 */
export function HandoverPanel({
    move,
    canManage,
}: {
    move: Move;
    canManage: boolean;
}) {
    const { busy, run } = useStorageAction();
    const { state, label, line } = handoverWords(move);
    const disk = move.scope === 'storage';
    const steps: readonly string[] = disk ? DISK_STEPS : SERVICE_STEPS;
    const at = stepOf(move.phase, disk);
    const over = move.phase === 'ended';
    const running = state === 'progress';
    const arrived = over && move.status !== 'cancelled';

    return (
        <article
            aria-label={`Moving ${disk ? move.storage : 'to another server'} from ${move.source} to ${move.target}`}
            className="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 border-b bg-recessed px-4 pt-3 pb-4">
                <Side
                    name={move.source}
                    device={move.sourceDevice.kind}
                    dimmed={at >= 2 || arrived}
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
                <Side
                    name={move.target}
                    device={move.targetDevice.kind}
                    dimmed={
                        move.status === 'cancelling' ||
                        move.status === 'cancelled'
                    }
                />
            </div>
            <div className="flex flex-col gap-5 p-5">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                    <div className="flex min-w-0 flex-1 basis-60 flex-col gap-1.5">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <StatusPill state={state} label={label} />
                            {move.createdAt && !over && (
                                <span className="type-small text-muted-foreground">
                                    Started <TimeAgo value={move.createdAt} />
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
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            {move.canRetry && (
                                <Button
                                    size="sm"
                                    disabled={busy}
                                    onClick={() => run(retry(move.id))}
                                >
                                    Try again
                                </Button>
                            )}
                            {move.canCancel && (
                                <ConfirmPopover
                                    title="Cancel the move?"
                                    consequence={
                                        disk && at >= 2
                                            ? `Everything starts on ${move.source} again. If ${move.storage} is detached already, attach it there first.`
                                            : `Everything stays on ${move.source}.`
                                    }
                                    confirmLabel="Cancel move"
                                    cancelLabel="Keep moving"
                                    onConfirm={() => run(cancel(move.id))}
                                >
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                    >
                                        Cancel
                                    </Button>
                                </ConfirmPopover>
                            )}
                            {move.canClose && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => run(cancel(move.id))}
                                >
                                    Close
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                {!over && move.phase !== 'returning' && (
                    <ol
                        className="grid gap-1.5"
                        style={{
                            gridTemplateColumns: `repeat(${steps.length}, minmax(0, 1fr))`,
                        }}
                    >
                        {steps.map((step, index) => (
                            <li
                                key={step}
                                aria-current={index === at ? 'step' : undefined}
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
                                                running &&
                                                'motion-safe:animate-[wake-bar_1.6s_ease-in-out_infinite] motion-reduce:opacity-35',
                                        )}
                                        style={{
                                            width:
                                                index < at
                                                    ? '100%'
                                                    : index > at
                                                      ? '0%'
                                                      : '30%',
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
                )}

                {move.asksOff && canManage && (
                    <SourceOff move={move} busy={busy} run={run} />
                )}

                {move.items.length > 0 && !over && (
                    <ul className="divide-y rounded-lg border">
                        {move.items.map((item) => (
                            <ItemRow
                                key={item.id}
                                item={item}
                                action={
                                    canManage &&
                                    item.status === 'failed' &&
                                    item.canRetry && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            onClick={() =>
                                                run(
                                                    retryItem({
                                                        move: move.id,
                                                        item: item.id,
                                                    }),
                                                )
                                            }
                                        >
                                            Try again
                                        </Button>
                                    )
                                }
                            />
                        ))}
                    </ul>
                )}
            </div>
        </article>
    );
}

function SourceOff({
    move,
    busy,
    run,
}: {
    move: Move;
    busy: boolean;
    run: ReturnType<typeof useStorageAction>['run'];
}) {
    const [off, setOff] = useState(false);
    const disk = move.scope === 'storage';

    return (
        <Callout
            tone="error"
            title={`${move.source} went offline`}
            actions={
                <Button
                    size="sm"
                    disabled={!off || busy}
                    onClick={() => run(confirmOff(move.id))}
                >
                    Go on without it
                </Button>
            }
        >
            {disk
                ? `If ${move.source} is still running with this disk, both servers write to it and the data is destroyed.`
                : `If ${move.source} is still running, both servers write to the same files and the data is destroyed.`}
            <label className="mt-3 flex cursor-pointer items-start gap-2.5 text-foreground">
                <Checkbox
                    className="mt-0.5"
                    checked={off}
                    onCheckedChange={(checked) => setOff(checked === true)}
                />
                {disk
                    ? `The disk is detached from ${move.source}, or ${move.source} is turned off`
                    : `${move.source} is turned off`}
            </label>
        </Callout>
    );
}

const ITEM: Partial<Record<App.Enums.Moves.MoveItemStatus, string>> = {
    pending: 'Runs',
    building: 'Building',
    backing_up: 'Backing up',
    stopping: 'Stopping',
    preparing: 'Stopped',
    starting: 'Starting',
    done: 'Done',
    failed: 'Didn’t work',
    skipped: 'Left out',
    rolling_back: 'Going back',
    rolled_back: 'Went back',
    cancelled: 'Stayed',
};

function ItemRow({ item, action }: { item: Item; action: React.ReactNode }) {
    const failed = item.status === 'failed';

    return (
        <li className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-2.5">
            <span className="flex min-w-0 flex-1 basis-40 flex-col">
                {item.href ? (
                    <Link
                        href={item.href}
                        className="truncate rounded-sm type-body font-medium hover:underline hover:underline-offset-4"
                    >
                        {item.service}
                    </Link>
                ) : (
                    <span className="truncate type-body font-medium">
                        {item.service}
                    </span>
                )}
                <span
                    className={cn(
                        'type-small',
                        failed ? 'text-destructive' : 'text-muted-foreground',
                    )}
                >
                    {failed && item.message ? item.message : item.scope}
                </span>
            </span>
            {action || (
                <span className="shrink-0 type-small text-muted-foreground">
                    {item.loadingImage
                        ? 'Loading its image'
                        : ITEM[item.status]}
                </span>
            )}
        </li>
    );
}

function Side({
    name,
    device,
    dimmed,
}: {
    name: string;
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
                type="own"
                server={device}
                status={dimmed ? 'offline' : 'online'}
                size={128}
                className="max-w-full"
            />
            <span className="max-w-full truncate type-label">{name}</span>
        </span>
    );
}

/** Data that ran on two servers after a takeover, until someone has checked it. */
export function TakeoverNotes({
    takeovers,
    canManage,
}: {
    takeovers: App.Data.Storage.TakeoverData[];
    canManage: boolean;
}) {
    const { busy, run } = useStorageAction();

    return takeovers.map((takeover) => (
        <Callout
            key={takeover.id}
            tone="error"
            title={takeover.title}
            actions={
                canManage &&
                takeover.canClose && (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => run(close(takeover.id))}
                    >
                        I checked the data
                    </Button>
                )
            }
        >
            {takeover.text}
        </Callout>
    ));
}
