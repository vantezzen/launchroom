import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { Section } from '@/components/patterns/section';
import { Status } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { KeepPlace } from '@/components/patterns/keep-place';
import { ServerStorages } from '@/features/storage/server-storages';
import { StorageSuggestionList } from '@/features/storage/suggestion';
import { shortAge } from '@/lib/format';
import { cn } from '@/lib/utils';
import { formatFreeOf, formatSize } from '@/features/servers/format';
import { freeSpace, tab } from '@/routes/servers';
import { show as showDisk } from '@/routes/storage/servers';

type Disk = App.Data.Servers.ServerDiskData;

/** One rounding rule for server sizes (features/servers/format.ts). */
function size(mb: number | null): string {
    return mb === null ? '—' : formatSize(mb);
}

/** "Removed 4 images and 1.2 GB" from a cleanup's numbers. */
function removed(images: number, containers: number, mb: number): string {
    const parts = [
        images > 0 ? `${images} ${images === 1 ? 'image' : 'images'}` : null,
        containers > 0
            ? `${containers} stopped ${containers === 1 ? 'container' : 'containers'}`
            : null,
    ].filter((part): part is string => part !== null);

    if (parts.length === 0 && mb === 0) {
        return 'Nothing to remove';
    }

    return `Removed ${parts.length > 0 ? parts.join(' and ') + ', ' : ''}${size(mb)} freed`;
}

function CleanupLine({ disk }: { disk: Disk }) {
    const task = disk.cleanupTask;

    if (task && (task.status === 'pending' || task.status === 'leased')) {
        return <Status state="progress" label="Cleaning up" />;
    }

    if (task?.status === 'failed' || task?.status === 'cancelled') {
        return (
            <Status
                state="failed"
                label="Cleanup didn’t finish"
                detail={task.error ?? undefined}
            />
        );
    }

    if (task?.status === 'succeeded' && task.reclaimedMb !== null) {
        return (
            <span className="type-small text-muted-foreground">
                {removed(
                    task.removedImages ?? 0,
                    task.removedContainers ?? 0,
                    task.reclaimedMb,
                )}{' '}
                {task.finishedAt && shortAge(task.finishedAt)}
            </span>
        );
    }

    const last = disk.lastCleanup;

    if (!last) {
        return (
            <span className="type-small text-muted-foreground">
                Unused images are removed daily and when the disk is 85% full.
            </span>
        );
    }

    return (
        <span className="type-small text-muted-foreground">
            Last cleanup {shortAge(last.at)}:{' '}
            {removed(
                last.removedImages,
                last.removedContainers,
                last.reclaimedMb,
            ).toLowerCase()}
        </span>
    );
}

/** What Docker and launchroom keep on the disk besides the data of services. */
export function dockerFiles(disk: Disk): { label: string; value: string }[] {
    const facts = [
        { label: 'Images', value: size(disk.imagesMb) },
        { label: 'Build cache', value: size(disk.buildCacheMb) },
    ];

    if (disk.walBacklogMb !== null && disk.walBacklogMb > 0) {
        facts.push({
            label: 'Waiting backup data',
            value: size(disk.walBacklogMb),
        });
    }

    if (disk.registryMb !== null) {
        facts.push({ label: 'Image registry', value: size(disk.registryMb) });
    }

    return facts;
}

/** The last cleanup and "Free space now". Data of services is never removed by it. */
export function DiskCleanup({
    serverId,
    disk,
    className,
}: {
    serverId: string;
    disk: Disk;
    className?: string;
}) {
    const [busy, setBusy] = useState(false);
    const running =
        disk.cleanupTask?.status === 'pending' ||
        disk.cleanupTask?.status === 'leased';
    const free = () => {
        setBusy(true);
        router.post(
            freeSpace(serverId).url,
            {},
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <div
            className={cn(
                'flex flex-wrap items-center justify-between gap-3',
                className,
            )}
        >
            <CleanupLine disk={disk} />
            {disk.canFreeSpace ? (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={free}
                    disabled={busy || running}
                >
                    Free space now
                </Button>
            ) : (
                disk.freeSpaceUnavailable && (
                    <span className="type-small text-muted-foreground">
                        {disk.freeSpaceUnavailable}
                    </span>
                )
            )}
        </div>
    );
}

/** "in about 3 days", as the alert says it. */
function fullIn(days: number): string {
    const whole = Math.round(days);

    return days < 1
        ? 'in less than a day'
        : whole === 1
          ? 'in about a day'
          : `in about ${whole} days`;
}

/**
 * A nearly full disk, or one that will be full soon (D169): names what
 * takes the most and links straight to it.
 */
export function DiskPressure({
    disk,
}: {
    disk: Pick<Disk, 'freeMb' | 'totalMb' | 'cause' | 'forecast'>;
}) {
    const { cause, forecast, freeMb, totalMb } = disk;
    const percent =
        freeMb !== null && totalMb
            ? ((totalMb - freeMb) * 100) / totalMb
            : null;
    const full = percent !== null && percent >= 80;

    if (!full && !forecast) {
        return null;
    }

    return (
        <Callout
            tone={percent !== null && percent >= 90 ? 'error' : 'warning'}
            title={
                forecast
                    ? `The disk will be full ${fullIn(forecast.daysLeft)}`
                    : `Only ${size(disk.freeMb)} left on the disk`
            }
            actions={
                cause?.service && (
                    <Button asChild size="sm" variant="outline">
                        <Link href={cause.href}>Open {cause.label}</Link>
                    </Button>
                )
            }
        >
            {forecast && (
                <>
                    It grew by about {size(forecast.perDayMb)} a day recently
                    and has {size(forecast.freeMb)} left.{' '}
                </>
            )}
            {cause && (
                <>
                    {cause.label}
                    {cause.detail ? ` (${cause.detail})` : ''}{' '}
                    {cause.label === 'Images' ? 'take' : 'takes'}{' '}
                    {size(cause.sizeMb)}.
                </>
            )}
        </Callout>
    );
}

/**
 * Overview → Disk (G18): how full the disk is, what takes it (volumes
 * by size, images, build cache, waiting backups), file entries, the last
 * cleanup and "Free space now". Volumes are never removed by a cleanup.
 */
export function ServerDisk({
    serverId,
    disk,
    suggestions = [],
    showTotal = true,
    asOf = null,
}: {
    serverId: string;
    disk: Disk;
    /** Services that fill up one of its disks (D170). */
    suggestions?: App.Data.Storage.StorageSuggestionData[];
    /**
     * False while the Usage tile already shows how full the disk is: a page
     * shows a metric once (design-system §3.3), so this section is about
     * what takes the space.
     */
    showTotal?: boolean;
    /** An offline server's numbers are old: "As of 26d ago", greyed. */
    asOf?: string | null;
}) {
    const [all, setAll] = useState(false);
    const total = disk.totalMb ?? 0;
    const used = total > 0 && disk.freeMb !== null ? total - disk.freeMb : null;
    const percent = used !== null && total > 0 ? (used * 100) / total : null;
    const volumes = all ? disk.volumes : disk.volumes.slice(0, 6);
    const volumeMb = disk.volumes.reduce((sum, v) => sum + v.sizeMb, 0);
    const retired = disk.volumes.filter((v) => v.retired);
    const lowInodes =
        disk.inodesFreePercent !== null && disk.inodesFreePercent < 10;

    const facts = [
        { label: 'Volumes', value: size(volumeMb) },
        ...dockerFiles(disk),
    ];

    return (
        <Section
            id="disk"
            className="scroll-mt-20"
            title={showTotal ? 'Disk' : 'Disk usage'}
            description={asOf ? `As of ${shortAge(asOf)}` : undefined}
            actions={
                <Button asChild size="sm" variant="ghost">
                    <Link href={showDisk(serverId)}>Open disk</Link>
                </Button>
            }
        >
            <div
                className={cn(
                    'flex flex-col rounded-xl border bg-card shadow-card',
                    // Old numbers look old: greyed, never shown as current.
                    asOf && 'opacity-60 saturate-0',
                )}
            >
                <div className="flex flex-col gap-3 p-6">
                    <div
                        className={cn(
                            'flex flex-wrap items-baseline justify-between gap-2',
                            !showTotal &&
                                disk.inodesFreePercent === null &&
                                'hidden',
                        )}
                    >
                        <span className="type-body">
                            {!showTotal
                                ? null
                                : disk.freeMb !== null && total > 0
                                  ? formatFreeOf(disk.freeMb, total)
                                  : 'Not reported yet'}
                        </span>
                        {disk.inodesFreePercent !== null && (
                            <span
                                className={cn(
                                    'type-small tabular-nums',
                                    lowInodes
                                        ? 'text-status-progress'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {lowInodes && 'Few file entries left: '}
                                {Math.floor(disk.inodesFreePercent)}% of file
                                entries free
                            </span>
                        )}
                    </div>
                    {showTotal && percent !== null && (
                        <div
                            className="h-1.5 overflow-hidden rounded-full bg-recessed"
                            role="meter"
                            aria-label="Disk used"
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-valuenow={Math.round(percent)}
                        >
                            <div
                                className={cn(
                                    'h-full rounded-full',
                                    percent >= 90
                                        ? 'bg-status-error'
                                        : percent >= 80
                                          ? 'bg-status-progress'
                                          : 'bg-foreground',
                                )}
                                style={{ width: `${Math.min(100, percent)}%` }}
                            />
                        </div>
                    )}
                    <dl className="grid grid-cols-2 gap-x-6 gap-y-3 pt-1 sm:grid-cols-4">
                        {facts.map((fact) => (
                            <div key={fact.label} className="flex flex-col">
                                <dt className="type-small text-muted-foreground">
                                    {fact.label}
                                </dt>
                                <dd className="type-body tabular-nums">
                                    {fact.value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </div>

                {disk.volumes.length > 0 && (
                    <div className="border-t px-6 py-3">
                        <ul className="divide-y">
                            {volumes.map((volume) => (
                                <li
                                    key={volume.id}
                                    className="flex items-baseline justify-between gap-3 py-2"
                                >
                                    <span className="flex min-w-0 flex-col">
                                        <span className="truncate type-body">
                                            {volume.href ? (
                                                <Link
                                                    href={volume.href}
                                                    className="rounded-sm hover:underline hover:underline-offset-4 focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                                                >
                                                    {volume.label}
                                                </Link>
                                            ) : (
                                                volume.label
                                            )}
                                            {volume.retired && (
                                                <span className="ml-2 type-small text-muted-foreground">
                                                    No longer used
                                                </span>
                                            )}
                                        </span>
                                        <span className="truncate type-small text-muted-foreground">
                                            {[volume.detail, volume.mountPath]
                                                .filter(Boolean)
                                                .join(', ')}
                                        </span>
                                    </span>
                                    <span className="shrink-0 type-small tabular-nums">
                                        {size(volume.sizeMb)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-2 type-small text-muted-foreground">
                            <span>
                                {disk.measuredAt && (
                                    <>
                                        Measured{' '}
                                        <TimeAgo value={disk.measuredAt} />
                                    </>
                                )}
                                {retired.length > 0 && (
                                    <>
                                        {disk.measuredAt && '. '}
                                        <Link
                                            href={
                                                tab({
                                                    server: serverId,
                                                    tab: 'settings',
                                                }).url
                                            }
                                            className="text-signal underline-offset-4 hover:underline"
                                        >
                                            Review unused volumes
                                        </Link>
                                    </>
                                )}
                            </span>
                            {disk.volumes.length > 6 && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => setAll(!all)}
                                >
                                    {all
                                        ? 'Show fewer'
                                        : `All ${disk.volumes.length} volumes`}
                                </Button>
                            )}
                        </div>
                    </div>
                )}

                <DiskCleanup
                    serverId={serverId}
                    disk={disk}
                    className="border-t px-6 py-3"
                />
            </div>
            {disk.storages.length > 0 && (
                <ServerStorages storages={disk.storages} />
            )}
            <KeepPlace>
                <StorageSuggestionList
                    suggestions={suggestions}
                    prop="storageSuggestions"
                />
            </KeepPlace>
        </Section>
    );
}
