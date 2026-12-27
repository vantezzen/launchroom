import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { ServiceGlyph } from '@/components/service-glyph';
import { Button } from '@/components/ui/button';
import { formatBytes } from '@/lib/format';
import { MoveStorageDialog } from './move-dialog';

type Service = App.Data.Storage.StorageServiceData;

/**
 * How each service is called in one line: by its name, with the project
 * where a name repeats, and with the environment where that repeats too.
 */
export function distinctNames(
    services: Pick<Service, 'name' | 'detail'>[],
): string[] {
    const project = (service: Pick<Service, 'detail'>) =>
        service.detail.split(' / ')[0];

    return services.map((service) => {
        const same = services.filter((other) => other.name === service.name);

        if (same.length === 1) {
            return service.name;
        }

        return same.filter((other) => project(other) === project(service))
            .length === 1
            ? `${service.name} (${project(service)})`
            : `${service.name} (${service.detail})`;
    });
}

/** The first few services on a storage, in one quiet line. */
export function ServiceLine({
    services,
    empty = 'No services',
}: {
    services: Service[];
    empty?: string;
}) {
    if (services.length === 0) {
        return (
            <p className="flex h-6 items-center type-small text-muted-foreground">
                {empty}
            </p>
        );
    }

    const shown = services.slice(0, 4);
    const rest = services.length - shown.length;

    return (
        <p className="flex h-6 min-w-0 items-center gap-2 type-small">
            <span aria-hidden="true" className="flex shrink-0 -space-x-1">
                {shown.map((service) => (
                    <span
                        key={service.instanceId}
                        className="flex size-6 items-center justify-center rounded-md bg-card ring-2 ring-card"
                    >
                        <ServiceGlyph logo={service.logo} size="sm" />
                    </span>
                ))}
            </span>
            <span className="truncate text-muted-foreground">
                {distinctNames(services).slice(0, 2).join(', ')}
                {services.length > 2 && ` and ${rest + shown.length - 2} more`}
            </span>
        </p>
    );
}

/** Every service on a storage with the size of its data, biggest first. */
export function ServiceRows({
    services,
    canMove = false,
}: {
    services: Service[];
    canMove?: boolean;
}) {
    const [moving, setMoving] = useState<Service | null>(null);
    const sorted = [...services].sort(
        (a, b) => (b.bytes ?? 0) - (a.bytes ?? 0),
    );

    return (
        <>
            <ul className="divide-y rounded-xl border bg-card shadow-card">
                {sorted.map((service) => (
                    <li
                        key={`${service.instanceId}-${service.server}`}
                        className="flex items-center transition-colors duration-fast first:rounded-t-xl last:rounded-b-xl hover:bg-hover"
                    >
                        <Link
                            href={service.href}
                            className="flex min-w-0 flex-1 items-center gap-3.5 py-3.5 pr-4 pl-5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                        >
                            <ServiceGlyph logo={service.logo} />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate type-body font-medium">
                                    {service.name}
                                </span>
                                <span className="truncate type-small text-muted-foreground">
                                    {service.detail}
                                </span>
                            </span>
                            <span className="shrink-0 type-body tabular-nums">
                                {service.bytes === null ? (
                                    <span className="type-small text-muted-foreground">
                                        Not measured yet
                                    </span>
                                ) : (
                                    formatBytes(service.bytes)
                                )}
                            </span>
                        </Link>
                        {canMove && (
                            <Button
                                size="sm"
                                variant="outline"
                                className="mr-4 shrink-0"
                                aria-label={`Move ${service.name} to another storage`}
                                onClick={() => setMoving(service)}
                            >
                                Move
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
            {moving && (
                <MoveStorageDialog
                    instanceId={moving.instanceId}
                    service={moving.name}
                    open
                    onOpenChange={(open) => !open && setMoving(null)}
                />
            )}
        </>
    );
}
