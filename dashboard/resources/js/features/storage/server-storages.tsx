import { Link } from '@inertiajs/react';
import { StatusPill } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { freeOf, storageLed, storageStatus } from './format';
import type { Storage } from './format';
import { SpaceBar } from './space-bar';
import { SpeedMark } from './speed';

/** The disks and network storage connected to a server, on its own page below its built-in disk. */
export function ServerStorages({ storages }: { storages: Storage[] }) {
    return (
        <ul className="grid gap-3.5 md:grid-cols-2">
            {storages.map((storage) => {
                const { state, label } = storageStatus(storage);

                return (
                    <li key={storage.id} className="min-w-0">
                        <Link
                            href={storage.href}
                            className="flex h-full items-center gap-4 rounded-xl border bg-card py-3 pr-5 pl-3 shadow-card transition-colors duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            <StorageImage
                                type={storage.type}
                                status={storageLed(storage)}
                                size={104}
                            />
                            <span className="flex min-w-0 flex-1 flex-col gap-2">
                                <span className="flex min-w-0 items-center justify-between gap-2">
                                    <span className="truncate type-body font-medium">
                                        {storage.name}
                                    </span>
                                    {state === 'active' ? (
                                        <SpeedMark
                                            rating={storage.speed?.rating}
                                            className="shrink-0"
                                        />
                                    ) : (
                                        <StatusPill
                                            state={state}
                                            label={label}
                                        />
                                    )}
                                </span>
                                <SpaceBar
                                    total={storage.totalBytes}
                                    free={storage.freeBytes}
                                    services={storage.usedByServicesBytes}
                                    copies={storage.oldCopiesBytes}
                                />
                                <span className="truncate type-small text-muted-foreground tabular-nums">
                                    {freeOf(
                                        storage.freeBytes,
                                        storage.totalBytes,
                                    )}
                                </span>
                            </span>
                        </Link>
                    </li>
                );
            })}
        </ul>
    );
}
