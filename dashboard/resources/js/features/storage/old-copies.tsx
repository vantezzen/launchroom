import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { MetaLine } from '@/components/patterns/meta-line';
import { Status } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { formatBytes } from '@/lib/format';
import { destroy } from '@/routes/storage/copies';
import { useStorageAction } from './request';

type Copy = App.Data.Storage.StorageCopyData;

const REASON: Record<App.Enums.Storage.VolumeCopyReason, string> = {
    moved: 'Left after a move',
    moved_back: 'Left after going back',
    restored: 'Before a restore',
    unfinished: 'Unfinished copy',
};

/**
 * Data left where a service used to keep it (D170). It is complete as of the
 * move and only goes when someone deletes it.
 */
export function OldCopies({
    copies,
    canDelete,
    place = false,
}: {
    copies: Copy[];
    canDelete: boolean;
    /** Say where each one is (a list over several storages). */
    place?: boolean;
}) {
    const { run } = useStorageAction();

    return (
        <ul className="divide-y rounded-xl border bg-card shadow-card">
            {copies.map((copy) => (
                <li
                    key={copy.id}
                    className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-3.5"
                >
                    <span className="flex min-w-0 flex-col">
                        <span className="truncate type-body font-medium">
                            {copy.label}
                        </span>
                        <MetaLine className="type-small text-muted-foreground">
                            {REASON[copy.reason]}
                            {copy.createdAt && (
                                <TimeAgo value={copy.createdAt} />
                            )}
                            {place && copy.place}
                        </MetaLine>
                        {copy.lost && copy.status !== 'requested' && (
                            <span className="type-small text-status-progress">
                                {copy.lost}, so this may be the only copy left.
                            </span>
                        )}
                        {copy.message && (
                            <span className="type-small text-status-progress">
                                {copy.message}
                            </span>
                        )}
                    </span>
                    <span className="flex shrink-0 items-center gap-3">
                        <span className="type-body tabular-nums">
                            {copy.bytes === null ? '' : formatBytes(copy.bytes)}
                        </span>
                        {copy.status === 'requested' ? (
                            <Status
                                state={copy.message ? 'warning' : 'progress'}
                                label={
                                    copy.message
                                        ? 'Not deleted yet'
                                        : 'Deleting'
                                }
                                className="type-small"
                            />
                        ) : (
                            canDelete &&
                            !copy.needed &&
                            copy.lost === null && (
                                <ConfirmPopover
                                    title={`Delete the old copy of ${copy.label}?`}
                                    consequence="This can’t be undone. The service keeps running with its current data."
                                    confirmLabel="Delete old copy"
                                    tone="destructive"
                                    onConfirm={() => run(destroy(copy.id))}
                                >
                                    <Button size="sm" variant="outline">
                                        Delete
                                    </Button>
                                </ConfirmPopover>
                            )
                        )}
                    </span>
                </li>
            ))}
        </ul>
    );
}
