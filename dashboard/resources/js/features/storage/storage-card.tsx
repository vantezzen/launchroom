import { HardDrive, Plus } from 'lucide-react';
import { ObjectCard } from '@/components/cards/object-card';
import { DeviceImage } from '@/components/devices/device-image';
import { serverStatus, StatusPill } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { Button } from '@/components/ui/button';
import { deviceKind, deviceStatus } from '@/features/servers/format';
import { formatBytes, plural, listNames } from '@/lib/format';
import {
    bytesOf,
    freeOf,
    fullIn,
    storageLed,
    storageStatus,
    TYPE_LABEL,
    usedPercent,
} from './format';
import type { Host, Storage } from './format';
import { ServiceLine } from './service-list';
import { SpaceBar } from './space-bar';
import { SpeedMark } from './speed';

type Found = App.Data.Storage.FoundDiskData;

/** What a card says when something is off; one line, no icon wall. */
function problem(storage: Storage): string | null {
    if (storage.failure) {
        return storage.failure;
    }

    if (storage.conflict.length > 0) {
        return `Also connected to ${listNames(storage.conflict)}. Only one server may use it.`;
    }

    return (
        storage.servers.find(
            (server) => server.problem && !server.connectFailure,
        )?.problem ?? null
    );
}

/** A disk or network storage as an object: its picture, how full it is, who uses it, how fast it is. */
export function StorageCard({ storage }: { storage: Storage }) {
    const { state, label } = storageStatus(storage);
    const issue = problem(storage);
    const warning =
        issue === null &&
        storage.forecast !== null &&
        storage.forecast.daysLeft <= 30
            ? fullIn(storage.forecast.daysLeft)
            : null;

    return (
        <ObjectCard
            title={storage.name}
            subtitle={[TYPE_LABEL[storage.type], storage.model]
                .filter(Boolean)
                .join(', ')}
            href={storage.href}
            tone={state === 'failed' ? 'error' : 'default'}
            media={
                <StorageImage
                    type={storage.type}
                    status={storageLed(storage)}
                    size={208}
                    className="mt-1"
                />
            }
            mediaLabel={listNames(storage.servers.map((seen) => seen.name))}
            status={
                state !== 'active' && <StatusPill state={state} label={label} />
            }
            footer={
                <>
                    <ServiceLine services={storage.services} />
                    <SpeedMark
                        rating={storage.speed?.rating}
                        untested={storage.testing ? 'Testing' : 'Not tested'}
                        className="shrink-0"
                    />
                </>
            }
        >
            {issue ? (
                <p className="min-h-[58px] type-body text-muted-foreground">
                    {issue}
                </p>
            ) : (
                <Space
                    total={storage.totalBytes}
                    free={storage.freeBytes}
                    services={storage.usedByServicesBytes}
                    copies={storage.oldCopiesBytes}
                    note={warning}
                />
            )}
        </ObjectCard>
    );
}

function Space({
    total,
    free,
    services,
    copies,
    note = null,
}: {
    total: number | null;
    free: number | null;
    services: number;
    copies: number;
    note?: string | null;
}) {
    const percent = usedPercent(total, free);

    return (
        <div className="flex flex-col gap-2.5">
            <div className="flex items-baseline justify-between gap-3">
                <span className="truncate type-body tabular-nums">
                    {freeOf(free, total)}
                </span>
                {note ? (
                    <span className="shrink-0 type-small text-status-progress">
                        {note}
                    </span>
                ) : (
                    percent !== null && (
                        <span className="shrink-0 type-small text-muted-foreground tabular-nums">
                            {Math.round(percent)}% used
                        </span>
                    )
                )}
            </div>
            <SpaceBar
                total={total}
                free={free}
                services={services}
                copies={copies}
            />
        </div>
    );
}

/** A server's built-in disk, where data goes unless a storage is picked. */
export function BuiltInDiskCard({ host }: { host: Host }) {
    const { state, label } = serverStatus[host.status];

    return (
        <ObjectCard
            title={host.name}
            subtitle={TYPE_LABEL.own}
            href={host.href}
            media={
                <DeviceImage
                    device={deviceKind(host)}
                    status={deviceStatus(host.status)}
                    size={208}
                    className="mt-1"
                />
            }
            status={!host.online && <StatusPill state={state} label={label} />}
            footer={
                <>
                    <ServiceLine services={host.services} />
                    <SpeedMark
                        rating={host.speed?.rating}
                        className="shrink-0"
                    />
                </>
            }
        >
            <Space
                total={host.totalBytes}
                free={host.freeBytes}
                services={bytesOf(host.services)}
                copies={bytesOf(host.copies)}
                note={
                    host.online && host.forecast && host.forecast.daysLeft <= 30
                        ? fullIn(host.forecast.daysLeft)
                        : null
                }
            />
        </ObjectCard>
    );
}

/** A disk a server found that launchroom doesn't use yet, with its one action. */
export function FoundDiskCard({
    disk,
    server,
    onUse,
}: {
    disk: Found;
    server: string;
    onUse?: () => void;
}) {
    return (
        <article className="flex min-w-0 flex-col overflow-hidden rounded-[14px] border border-dashed">
            <div className="relative flex h-[150px] items-center justify-center border-b border-dashed">
                <StorageImage
                    type={disk.type}
                    outline
                    size={208}
                    className="mt-1"
                />
                <span className="absolute top-3 left-3 rounded-full border bg-card px-2 py-0.5 type-small text-muted-foreground">
                    {server}
                </span>
            </div>
            <div className="flex flex-1 flex-col gap-4 p-5">
                <div className="flex flex-col gap-1">
                    <h3 className="truncate type-heading">
                        {disk.action === 'take_over' ||
                        disk.action === 'redirect'
                            ? `${disk.storageName}${disk.from ? ` from ${disk.from}` : ''}`
                            : disk.action === 'fork'
                              ? `Copy of ${disk.storageName}`
                              : disk.action === 'adopt'
                                ? 'Disk with launchroom data'
                                : disk.action === 'join'
                                  ? `${disk.suggestedName}, also here`
                                  : disk.type === 'network'
                                    ? 'New network storage'
                                    : disk.action === 'create'
                                      ? (disk.label ?? 'Disk with files')
                                      : 'New disk'}
                    </h3>
                    <p className="type-body text-muted-foreground">
                        {formatBytes(disk.bytes)}
                        {disk.mountPoint
                            ? ` at ${disk.mountPoint}`
                            : `, ${disk.model ?? disk.name}${disk.filesystem ? ', not mounted' : ''}`}
                        {disk.services > 0 &&
                            `, ${plural(disk.services, 'service')}`}
                    </p>
                </div>
                {onUse && (
                    <Button
                        variant="outline"
                        className="mt-auto self-start"
                        onClick={onUse}
                    >
                        {disk.type === 'network' ? (
                            <Plus aria-hidden="true" />
                        ) : (
                            <HardDrive aria-hidden="true" />
                        )}
                        {disk.type === 'network'
                            ? 'Use this storage'
                            : disk.action === 'take_over' ||
                                disk.action === 'redirect'
                              ? `Use on ${server}`
                              : disk.action === 'fork'
                                ? 'Use as a separate storage'
                                : 'Use this disk'}
                    </Button>
                )}
            </div>
        </article>
    );
}
