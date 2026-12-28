import { Link } from '@inertiajs/react';
import { ChevronRight, Gauge } from 'lucide-react';
import { DeviceImage } from '@/components/devices/device-image';
import { EmptyState } from '@/components/patterns/empty-state';
import { KeepPlace } from '@/components/patterns/keep-place';
import { MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { serverStatus, Status, StatusPill } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { deviceKind, deviceStatus } from '@/features/servers/format';
import { DiskCleanup, dockerFiles } from '@/features/servers/server-disk';
import { store as testServer } from '@/routes/servers/test';
import { Fact, RetiredData, SpacePanel, SpeedSection } from './detail-parts';
import { DiskGrowth } from './disk-growth';
import { bytesOf, TYPE_LABEL, usedPercent } from './format';
import { StorageMovePanel } from './move-panel';
import { OldCopies } from './old-copies';
import { useStorageAction } from './request';
import { ServiceRows } from './service-list';
import { StorageSuggestionList } from './suggestion';

type PageData = App.Data.Storage.BuiltInDiskPageData;

/**
 * The page of a server's built-in disk (D170): like the page of any other
 * storage, without what only a storage someone added can do (rename,
 * disconnect, remove). It leads to its server.
 */
export function BuiltInDisk({
    page,
    suggestions,
    growth,
}: {
    page: PageData;
    /** Undefined until the deferred prop is there. */
    suggestions?: App.Data.Storage.StorageSuggestionData[];
    growth?: App.Data.Servers.DiskGrowthData | null;
}) {
    const { host, disk, can } = page;
    const { busy, run } = useStorageAction();
    const percent = usedPercent(host.totalBytes, host.freeBytes);
    const status = !host.online
        ? serverStatus[host.status]
        : percent !== null && percent >= 90
          ? { state: 'warning' as const, label: 'Almost full' }
          : { state: 'active' as const, label: 'Ready' };

    return (
        <Page className="gap-12">
            <PageHeader
                title={host.name}
                description={TYPE_LABEL.own}
                actions={
                    (page.canTest || page.testing) &&
                    can.manage && (
                        <Button
                            variant="outline"
                            disabled={busy || page.testing}
                            onClick={() => run(testServer(host.id))}
                        >
                            {page.testing ? (
                                <Spinner />
                            ) : (
                                <Gauge aria-hidden="true" />
                            )}
                            {page.testing ? 'Testing speed' : 'Test speed'}
                        </Button>
                    )
                }
            />

            <div className="flex flex-col gap-4">
                <SpacePanel
                    picture={
                        <StorageImage
                            type="disk"
                            status={deviceStatus(host.status)}
                            size={264}
                            className="max-w-full"
                        />
                    }
                    failed={status.state === 'failed'}
                    status={<StatusPill {...status} />}
                    space={host}
                    services={bytesOf(host.services)}
                    copies={bytesOf(host.copies)}
                    old={!host.online}
                />
                <ServerCard host={host} place={page.place} />
                <KeepPlace>
                    <StorageSuggestionList
                        suggestions={suggestions}
                        prop="suggestions"
                    />
                </KeepPlace>
            </div>

            <KeepPlace>
                <DiskGrowth growth={growth} />
            </KeepPlace>

            {page.moves.length > 0 && (
                <Section title="Moving now">
                    <div className="grid gap-4 xl:grid-cols-2">
                        {page.moves.map((move) => (
                            <StorageMovePanel
                                key={move.id}
                                move={move}
                                linked
                            />
                        ))}
                    </div>
                </Section>
            )}

            <div className="grid gap-12 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] lg:gap-8">
                <div className="flex min-w-0 flex-col gap-12">
                    <Section title="Services">
                        {host.services.length > 0 ? (
                            <ServiceRows
                                services={host.services}
                                canMove={can.move && host.online}
                            />
                        ) : (
                            <EmptyState title="No services">
                                No service keeps data on this disk.
                            </EmptyState>
                        )}
                    </Section>
                    {host.copies.length > 0 && (
                        <Section title="Old copies">
                            <OldCopies
                                copies={host.copies}
                                canDelete={can.manage}
                            />
                        </Section>
                    )}
                    {page.retired.length > 0 && (
                        <Section
                            title="Data of deleted services"
                            actions={
                                can.manage && (
                                    <Button asChild size="sm" variant="ghost">
                                        <Link href={page.retiredHref}>
                                            Manage
                                        </Link>
                                    </Button>
                                )
                            }
                        >
                            <RetiredData volumes={page.retired} />
                        </Section>
                    )}
                </div>
                <div className="flex min-w-0 flex-col gap-12">
                    <Section title="Other files">
                        <div className="flex flex-col rounded-xl border bg-card shadow-card">
                            <dl className="flex flex-col gap-2.5 p-5 type-body">
                                {dockerFiles(disk).map((fact) => (
                                    <Fact key={fact.label} label={fact.label}>
                                        {fact.value}
                                    </Fact>
                                ))}
                                {disk.measuredAt && (
                                    <Fact label="Measured">
                                        <TimeAgo value={disk.measuredAt} />
                                    </Fact>
                                )}
                            </dl>
                            <p className="px-5 pb-5 type-small text-muted-foreground">
                                A cleanup keeps recent build cache, up to 10 GB,
                                so the next builds stay fast.
                            </p>
                            <DiskCleanup
                                serverId={host.id}
                                disk={disk}
                                className="border-t px-5 py-3.5"
                            />
                        </div>
                    </Section>
                    <SpeedSection
                        speed={host.speed}
                        testing={page.testing}
                        failed={page.testFailed}
                        canTest={page.canTest}
                    />
                </div>
            </div>
        </Page>
    );
}

/** The server the disk is in; the card opens its page. */
function ServerCard({
    host,
    place,
}: {
    host: PageData['host'];
    place: string | null;
}) {
    const { state, label } = serverStatus[host.status];

    return (
        <Link
            href={host.serverHref}
            className="flex items-center gap-4 rounded-[14px] border bg-card py-2.5 pr-5 pl-4 shadow-card transition-colors duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            <DeviceImage
                device={deviceKind(host)}
                status={deviceStatus(host.status)}
                size={104}
                className="shrink-0"
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-small text-muted-foreground">Server</span>
                <span className="truncate type-body font-medium">
                    {host.name}
                </span>
                <MetaLine className="type-small text-muted-foreground">
                    <Status
                        state={state}
                        label={label}
                        className="type-small"
                    />
                    {place}
                </MetaLine>
            </span>
            <ChevronRight
                aria-hidden="true"
                className="size-4 shrink-0 text-muted-foreground"
            />
        </Link>
    );
}
