import type { DeviceStatus } from '@/components/devices/device-image';
import type { StatusState } from '@/components/status';
import { formatBytes, plural } from '@/lib/format';

export type Storage = App.Data.Storage.StorageData;
export type Host = App.Data.Storage.StorageHostData;
export type Speed = App.Data.Storage.StorageTestData;

/** The scale of design-system "speed": what a storage is good for, in one word. */
export const SPEED: Record<
    App.Enums.Storage.StorageSpeedRating,
    { label: string; detail: string; step: 1 | 2 | 3 }
> = {
    slow: {
        label: 'Slow',
        detail: 'Good for files and backups. Databases would wait for it.',
        step: 1,
    },
    fine: {
        label: 'Good',
        detail: 'Fine for files and most databases.',
        step: 2,
    },
    fast: {
        label: 'Fast',
        detail: 'Good for databases with a lot of traffic.',
        step: 3,
    },
};

export const TYPE_LABEL: Record<App.Enums.Storage.StorageType, string> = {
    own: 'Built-in disk',
    disk: 'Disk',
    network: 'Network storage',
};

/** What is wrong where one server sees a storage; null while all is well or not known yet. */
export function stateWord(
    type: App.Enums.Storage.StorageType,
    state: App.Enums.Storage.StorageState | null,
): string | null {
    const network = type === 'network';

    switch (state) {
        case 'mismatch':
            return network ? 'Another storage answers' : 'Other disk connected';
        case 'missing':
            return network ? 'Doesn’t answer' : 'Missing';
        case 'error':
            return 'Can’t be checked';
        case 'read_only':
            return 'Read-only';
        default:
            return null;
    }
}

/** What a storage's pill says: the worst thing about it first. */
export function storageStatus(storage: Storage): {
    state: StatusState;
    label: string;
} {
    if (storage.status === 'setting_up') {
        return { state: 'progress', label: 'Setting up' };
    }

    if (storage.status === 'failed') {
        return { state: 'failed', label: 'Setup failed' };
    }

    if (storage.status === 'detached') {
        return storage.servers.some((server) => server.inUse)
            ? { state: 'progress', label: 'Disconnecting' }
            : { state: 'idle', label: 'Safe to disconnect' };
    }

    if (storage.conflict.length > 0) {
        return { state: 'failed', label: 'On two servers' };
    }

    const used = storage.servers.filter(
        (server) => !server.connecting && server.connectFailure === null,
    );
    const states = used.map((server) => server.state);
    const worst = (['mismatch', 'missing', 'error', 'read_only'] as const).find(
        (state) => states.includes(state),
    );

    if (worst) {
        return {
            state: 'failed',
            label: stateWord(storage.type, worst) ?? '',
        };
    }

    if (used.some((server) => server.asksPublic)) {
        return { state: 'warning', label: 'Needs a confirmation' };
    }

    if (states.length > 0 && states.every((state) => state === null)) {
        return { state: 'progress', label: 'Checking' };
    }

    if (storage.testing) {
        return { state: 'progress', label: 'Testing speed' };
    }

    const percent = usedPercent(storage.totalBytes, storage.freeBytes);

    return percent !== null && percent >= 90
        ? { state: 'warning', label: 'Almost full' }
        : { state: 'active', label: 'Ready' };
}

export function storageLed(storage: Storage): DeviceStatus {
    const { state } = storageStatus(storage);

    switch (state) {
        case 'active':
            return 'online';
        case 'progress':
        case 'warning':
            return 'busy';
        case 'failed':
            return 'unreachable';
        default:
            return 'offline';
    }
}

export function usedPercent(
    total: number | null,
    free: number | null,
): number | null {
    return total === null || free === null || total <= 0
        ? null
        : ((total - free) * 100) / total;
}

export function bytesOf(items: { bytes: number | null }[]): number {
    return items.reduce((sum, item) => sum + (item.bytes ?? 0), 0);
}

/** "Full in about 3 days". */
export function fullIn(days: number): string {
    return days < 1
        ? 'Full in less than a day'
        : `Full in about ${plural(Math.round(days), 'day')}`;
}

/** "820 GB free of 1 TB". */
export function freeOf(free: number | null, total: number | null): string {
    if (total === null || free === null) {
        return 'Not measured yet';
    }

    return `${formatBytes(free)} free of ${formatBytes(total)}`;
}

/** "about 1 to 6 min": a unit both share is said once. */
export function aboutRange(least: number, most: number): string {
    const from = about(least);
    const to = about(most);

    if (from === to) {
        return from;
    }

    const unit = (words: string) =>
        words.slice(words.lastIndexOf(' ')).replace(/s$/, '');
    const start =
        least >= 60 && unit(from) === unit(to)
            ? from.slice(0, from.lastIndexOf(' '))
            : from;

    return `${start} to ${to.replace('about ', '')}`;
}

/** "about 4 min", from an estimate in seconds. */
export function about(seconds: number): string {
    if (seconds < 60) {
        return 'less than a minute';
    }

    const minutes = Math.round(seconds / 60);

    if (minutes < 60) {
        return `about ${minutes} min`;
    }

    const hours = Math.round(minutes / 30) / 2;

    return hours < 48
        ? `about ${hours} ${hours === 1 ? 'hour' : 'hours'}`
        : `about ${Math.round(hours / 24)} days`;
}

/**
 * Every disk and network storage in the order of the cards: what needs
 * someone first, then each server's built-in disk with the disks attached
 * to it, then network storage.
 */
export function inOrder({
    storages,
    servers,
}: {
    storages: Storage[];
    servers: Host[];
}): ({ storage: Storage } | { host: Host })[] {
    const broken = storages.filter(
        (storage) => storageStatus(storage).state === 'failed',
    );
    const fine = storages.filter((storage) => !broken.includes(storage));
    const attached = (host: Host) =>
        fine.filter(
            (storage) =>
                storage.type !== 'network' &&
                storage.servers[0]?.id === host.id,
        );
    const beside = servers.flatMap((host) => [
        { host },
        ...attached(host).map((storage) => ({ storage })),
    ]);

    return [
        ...broken.map((storage) => ({ storage })),
        ...beside,
        ...fine
            .filter(
                (storage) =>
                    !servers.some((h) => attached(h).includes(storage)),
            )
            .map((storage) => ({ storage })),
    ];
}
