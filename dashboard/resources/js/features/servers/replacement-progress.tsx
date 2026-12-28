import { router } from '@inertiajs/react';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { Status } from '@/components/status';
import { Button } from '@/components/ui/button';
import { pointLabel } from '@/features/backups/point-in-time';
import { useLiveProps } from '@/hooks/use-live-props';
import { vocabulary } from '@/lib/vocabulary';
import type { DeviceKind } from '@/components/devices/device-image';
import { TransferStrip } from '@/features/moves/transfer-strip';
import { backup } from '@/routes/servers/replace';

/** What a service's data goes back to, or went back to. */
function restoreText(
    restore: NonNullable<
        App.Data.Servers.ReplacedServiceProgressData['restore']
    >,
): string {
    if (restore.pointInTime === true) {
        return restore.restoredTo
            ? `Restored to its newest archived change, ${pointLabel(restore.restoredTo)}`
            : 'Restored to its newest archived change';
    }

    return restore.takenAt === null
        ? 'Restored from its latest backup'
        : `Restored from the backup of ${pointLabel(restore.takenAt)}`;
}

export function ReplacementProgress({
    replacement,
    oldDevice = 'unknown',
    newDevice = 'unknown',
    serving = false,
}: {
    replacement: App.Data.Servers.ServerReplacementData;
    oldDevice?: DeviceKind;
    newDevice?: DeviceKind;
    /** The old server took public traffic: the replacement does now. */
    serving?: boolean;
}) {
    const running = replacement.status === 'running';
    const current = replacement.services.find(
        (service) => !vocabulary.ReplacedServiceStatus[service.status].isDone,
    );
    const step = !running
        ? null
        : current
          ? `${vocabulary.ReplacedServiceStatus[current.status].label}: ${current.name}`
          : 'Starting';

    useLiveProps(['replacement', 'server'], { while: running, everyMs: 3000 });

    return (
        <section
            className="flex flex-col gap-4"
            aria-labelledby="replacement-progress"
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <h2 id="replacement-progress" className="type-heading">
                    {replacement.newServer} replaces {replacement.oldServer}
                </h2>
                <Status
                    state={
                        running
                            ? 'progress'
                            : replacement.error === null
                              ? 'active'
                              : 'warning'
                    }
                    label={
                        running
                            ? 'In progress'
                            : replacement.error === null
                              ? 'Done'
                              : 'Done with problems'
                    }
                />
            </div>
            <TransferStrip
                source={{
                    name: replacement.oldServer,
                    device: oldDevice,
                    status: 'offline',
                    gone: true,
                }}
                target={{
                    name: replacement.newServer,
                    device: newDevice,
                    status: 'online',
                    serving,
                }}
                step={step}
            />
            <p className="max-w-[65ch] type-body text-muted-foreground">
                Roles and labels moved to {replacement.newServer}, and{' '}
                {replacement.oldServer}’s key was revoked. If it comes back
                online, it stops its apps. Databases and volumes are restored
                first, then the services that ran there start.
            </p>
            {replacement.error !== null && (
                <p className="type-body">{replacement.error}</p>
            )}
            {replacement.services.length === 0 ? (
                <p className="type-body text-muted-foreground">
                    Nothing ran on {replacement.oldServer}.
                </p>
            ) : (
                <ul className="flex flex-col divide-y">
                    {replacement.services.map((service) => {
                        const { tone, label } =
                            vocabulary.ReplacedServiceStatus[service.status];

                        return (
                            <li
                                key={service.instance}
                                className="flex flex-col gap-1 py-3"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="type-body">
                                        {service.name}
                                    </span>
                                    <Status state={tone} label={label} />
                                </div>
                                <span className="type-small text-muted-foreground">
                                    {service.kind === 'stateful'
                                        ? service.status === 'left_out'
                                            ? 'Its place stays on record until you restore it'
                                            : service.restore !== null
                                              ? restoreText(service.restore)
                                              : 'Not restored: starts empty'
                                        : 'Re-placed after the data is back'}
                                </span>
                                {service.message !== null && (
                                    <span className="type-mono-small break-words text-muted-foreground">
                                        {service.message}
                                    </span>
                                )}
                                {service.backupFrom !== null && (
                                    <ConfirmPopover
                                        title="Restore the backup instead?"
                                        consequence={`Changes after ${pointLabel(service.backupFrom)} are lost. What was restored so far is kept as an old copy on ${replacement.newServer}.`}
                                        confirmLabel="Restore backup"
                                        align="start"
                                        onConfirm={() =>
                                            router.post(
                                                backup(replacement.oldServerId),
                                                { instance: service.instance },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            className="self-start"
                                        >
                                            Restore the backup from{' '}
                                            {pointLabel(service.backupFrom)}
                                        </Button>
                                    </ConfirmPopover>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
