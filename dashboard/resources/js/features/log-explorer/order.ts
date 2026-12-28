import type { LogEntry } from './types';

/**
 * A line's time as text that sorts by time: servers write nanoseconds
 * without trailing zeros, which `Date` cuts to milliseconds. The server
 * sorts the same way (App\Support\Logs\LogLineTime).
 */
export function timeKey(time: string): string {
    const match =
        /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/.exec(
            time,
        );

    if (!match) {
        return '';
    }

    const seconds =
        match[3] === 'Z' || match[3] === '+00:00'
            ? match[1]
            : new Date(`${match[1]}${match[3]}`).toISOString().slice(0, 19);

    return `${seconds}.${(match[2] ?? '').padEnd(9, '0')}`;
}

/** Newest first: by time, then by chunk and position (`<chunk>-<position>`). */
function newestFirst(a: LogEntry, b: LogEntry): number {
    const left = timeKey(a.time);
    const right = timeKey(b.time);

    if (left !== right) {
        return left < right ? 1 : -1;
    }

    const [chunkA, positionA = 0] = a.id.split('-').map(Number);
    const [chunkB, positionB = 0] = b.id.split('-').map(Number);

    return chunkB - chunkA || positionB - positionA;
}

/**
 * Live: new lines (newest first) into the loaded ones (newest first).
 * Services ship on their own schedule, so a new line can belong between
 * older ones; a line that is loaded already is not added again.
 */
export function mergeNewest<T extends LogEntry>(
    current: T[],
    incoming: T[],
): T[] {
    const merged: T[] = [];
    let index = 0;

    for (const entry of incoming) {
        while (
            index < current.length &&
            newestFirst(current[index], entry) < 0
        ) {
            merged.push(current[index++]);
        }

        if (current[index]?.id !== entry.id) {
            merged.push(entry);
        }
    }

    return merged.concat(current.slice(index));
}
