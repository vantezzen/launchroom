import type { StatusState } from '@/components/status';

/** Status word and state of one service of a move. */
export const itemStates: Record<
    App.Enums.Moves.MoveItemStatus,
    [StatusState, string]
> = {
    pending: ['idle', 'Waiting'],
    building: ['progress', 'Building'],
    backing_up: ['progress', 'Backing up'],
    stopping: ['progress', 'Stopping'],
    exporting: ['progress', 'Copying'],
    preparing: ['progress', 'Preparing'],
    importing: ['progress', 'Loading'],
    starting: ['progress', 'Starting'],
    done: ['active', 'Moved'],
    failed: ['failed', 'Failed'],
    rolling_back: ['progress', 'Going back'],
    rolled_back: ['idle', 'Back on the old server'],
    cancelled: ['idle', 'Stays'],
    skipped: ['idle', 'Skipped'],
    stopped: ['idle', 'Stopped'],
};

/** The state and word of an item, also for a status this build doesn't know yet. */
export function itemState(item: {
    status: App.Enums.Moves.MoveItemStatus;
    stream?: boolean;
    checking?: boolean;
    loadingImage?: boolean;
}): [StatusState, string] {
    if (item.stream && item.status === 'importing') {
        return ['progress', item.checking ? 'Checking the copy' : 'Copying'];
    }

    if (item.loadingImage) {
        return ['progress', 'Loading its image'];
    }

    return itemStates[item.status] ?? ['idle', item.status];
}

/** "Copying photos", "Loading the image of photos". */
export function itemAction(
    item: Parameters<typeof itemState>[0] & { name: string },
): string {
    return item.loadingImage && item.status !== 'importing'
        ? `Loading the image of ${item.name}`
        : `${itemState(item)[1]} ${item.name}`;
}

export const moveStates: Record<
    App.Enums.Moves.ServerMoveStatus,
    [StatusState, string]
> = {
    running: ['progress', 'Moving'],
    ready: ['active', 'Everything moved'],
    cancelling: ['progress', 'Cancelling'],
    completed: ['active', 'Done'],
    cancelled: ['idle', 'Cancelled'],
};

export const kindLabels: Record<App.Enums.Moves.MoveItemKind, string> = {
    stateless: 'No downtime',
    dump: 'Database',
    files: 'Files',
    in_place: 'No copy',
};
