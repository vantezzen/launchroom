import { Link, useForm } from '@inertiajs/react';
import {
    ArrowRightLeft,
    Gauge,
    MoreHorizontal,
    Pencil,
    Plug,
    Trash2,
    Unplug,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { EmptyState } from '@/components/patterns/empty-state';
import { KeepPlace } from '@/components/patterns/keep-place';
import { MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { TypedConfirmDialog } from '@/components/patterns/typed-confirm-dialog';
import { StatusPill } from '@/components/status';
import { StorageImage } from '@/components/storage/storage-image';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes, listNames, shortDuration } from '@/lib/format';
import {
    attach,
    confirmShared,
    destroy,
    detach,
    retry,
    test,
    update,
} from '@/routes/storage';
import { storageLed, storageStatus, TYPE_LABEL } from './format';
import { Fact, RetiredData, SpacePanel, SpeedSection } from './detail-parts';
import { DiskGrowth } from './disk-growth';
import { HandoverPanel, TakeoverNotes } from './handover-panel';
import { StorageMovePanel } from './move-panel';
import { OldCopies } from './old-copies';
import { NetworkSection } from './network-section';
import { PublicAddressButton } from './public-address';
import { useStorageAction } from './request';
import { ServerMoveDialog } from './server-move-dialog';
import { ServiceRows } from './service-list';

type PageData = App.Data.Storage.StorageShowPageData;

export function StorageDetail({
    page,
    growth,
}: {
    page: PageData;
    growth?: App.Data.Servers.DiskGrowthData | null;
}) {
    const { storage, can } = page;
    const onItsWay = page.handover !== null && page.handover.phase !== 'ended';
    const { state, label } = onItsWay
        ? { state: 'progress' as const, label: 'Moving' }
        : storageStatus(storage);
    const { busy, run } = useStorageAction();
    const [renaming, setRenaming] = useState(false);
    const [detaching, setDetaching] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [moving, setMoving] = useState(false);
    const ready = storage.status === 'ready';
    const detached = storage.status === 'detached';
    const connected = storage.servers.some(
        (server) => server.state === 'ready',
    );

    return (
        <Page className="gap-12">
            <PageHeader
                title={storage.name}
                description={
                    <MetaLine>
                        {TYPE_LABEL[storage.type]}
                        {listNames(storage.servers.map((seen) => seen.name))}
                        {page.addedAt && (
                            <span>
                                Added <TimeAgo value={page.addedAt} />
                            </span>
                        )}
                    </MetaLine>
                }
                actions={
                    can.manage && (
                        <>
                            {ready && (
                                <Button
                                    variant="outline"
                                    disabled={
                                        busy || storage.testing || !connected
                                    }
                                    onClick={() => run(test(storage.id))}
                                >
                                    {storage.testing ? (
                                        <Spinner />
                                    ) : (
                                        <Gauge aria-hidden="true" />
                                    )}
                                    {storage.testing
                                        ? 'Testing speed'
                                        : 'Test speed'}
                                </Button>
                            )}
                            {detached && (
                                <Button
                                    disabled={busy}
                                    onClick={() => run(attach(storage.id))}
                                >
                                    <Plug aria-hidden="true" /> Use again
                                </Button>
                            )}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="outline"
                                        size="icon"
                                        aria-label={`Options for ${storage.name}`}
                                    >
                                        <MoreHorizontal />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem
                                        onSelect={() => setRenaming(true)}
                                    >
                                        <Pencil /> Rename
                                    </DropdownMenuItem>
                                    {page.canMoveServer && (
                                        <DropdownMenuItem
                                            onSelect={() => setMoving(true)}
                                        >
                                            <ArrowRightLeft /> Move to another
                                            server
                                        </DropdownMenuItem>
                                    )}
                                    {ready && (
                                        <DropdownMenuItem
                                            onSelect={() => setDetaching(true)}
                                        >
                                            <Unplug /> Disconnect
                                        </DropdownMenuItem>
                                    )}
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        variant="destructive"
                                        onSelect={() => setRemoving(true)}
                                    >
                                        <Trash2 /> Remove from launchroom
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </>
                    )
                }
            />

            <div className="flex flex-col gap-4">
                <SpacePanel
                    picture={
                        <StorageImage
                            type={storage.type}
                            status={storageLed(storage)}
                            size={264}
                            className="max-w-full"
                        />
                    }
                    failed={state === 'failed'}
                    status={<StatusPill state={state} label={label} />}
                    space={storage}
                    services={storage.usedByServicesBytes}
                    copies={storage.oldCopiesBytes}
                    old={ready && !connected}
                />
                <Problems page={page} busy={busy} run={run} />
                <TakeoverNotes
                    takeovers={page.takeovers}
                    canManage={can.manage}
                />
            </div>

            <KeepPlace>
                <DiskGrowth growth={growth} />
            </KeepPlace>

            {page.handover && (
                <HandoverPanel move={page.handover} canManage={can.manage} />
            )}

            {storage.address && storage.status === 'ready' && (
                <NetworkSection page={page} />
            )}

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
                        {storage.services.length > 0 ? (
                            <ServiceRows
                                services={storage.services}
                                canMove={can.move && ready}
                            />
                        ) : (
                            <EmptyState title="No services">
                                Pick this storage when you add a database, or
                                move a service here from its Volumes settings.
                            </EmptyState>
                        )}
                    </Section>
                    {page.copies.length > 0 && (
                        <Section title="Old copies">
                            <OldCopies
                                copies={page.copies}
                                canDelete={can.manage}
                            />
                        </Section>
                    )}
                    {page.retired.length > 0 && (
                        <Section title="Data of deleted services">
                            <RetiredData volumes={page.retired} />
                        </Section>
                    )}
                    {page.unknownFolders.length > 0 && (
                        <Section
                            title="Unknown folders"
                            description="They may be from another launchroom installation. launchroom doesn’t delete them."
                        >
                            <ul className="divide-y rounded-xl border bg-card shadow-card">
                                {page.unknownFolders.map((folder) => (
                                    <li
                                        key={folder.name}
                                        className="flex items-center justify-between gap-4 px-5 py-3"
                                    >
                                        <code className="truncate type-mono-small">
                                            {folder.name}
                                        </code>
                                        {folder.bytes !== null && (
                                            <span className="shrink-0 type-small tabular-nums">
                                                {formatBytes(folder.bytes)}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    )}
                </div>
                <div className="flex min-w-0 flex-col gap-12">
                    <SpeedSection
                        speed={storage.speed}
                        testing={storage.testing}
                        failed={page.testFailed}
                        canTest={connected}
                        several={storage.servers.length > 1}
                    />
                    <Details page={page} />
                </div>
            </div>

            <ServerMoveDialog
                moving={{ kind: 'disk', id: storage.id, name: storage.name }}
                open={moving}
                onOpenChange={setMoving}
            />
            <RenameDialog
                storage={storage}
                open={renaming}
                onOpenChange={setRenaming}
            />
            <Dialog open={detaching} onOpenChange={setDetaching}>
                <DialogContent>
                    <DialogTitle>Disconnect {storage.name}?</DialogTitle>
                    {page.removeBlocked ? (
                        <p className="type-body text-muted-foreground">
                            {page.removeBlocked}
                        </p>
                    ) : (
                        <p className="type-body text-muted-foreground">
                            {storage.type === 'network'
                                ? 'launchroom stops using it. Everything on it stays.'
                                : 'launchroom stops using it and says when it is safe to take out. Everything on it stays.'}
                        </p>
                    )}
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="ghost">
                                {page.removeBlocked ? 'Close' : 'Cancel'}
                            </Button>
                        </DialogClose>
                        {!page.removeBlocked && (
                            <Button
                                disabled={busy}
                                onClick={() =>
                                    run(detach(storage.id), {}, () =>
                                        setDetaching(false),
                                    )
                                }
                            >
                                Disconnect
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {page.removeBlocked ? (
                <Dialog open={removing} onOpenChange={setRemoving}>
                    <DialogContent>
                        <DialogTitle>Remove {storage.name}?</DialogTitle>
                        <p className="type-body text-muted-foreground">
                            {page.removeBlocked}
                        </p>
                        <DialogFooter>
                            <DialogClose asChild>
                                <Button variant="ghost">Close</Button>
                            </DialogClose>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            ) : (
                <TypedConfirmDialog
                    open={removing}
                    onOpenChange={setRemoving}
                    title="Remove this storage?"
                    object={{
                        name: storage.name,
                        detail: listNames(
                            storage.servers.map((seen) => seen.name),
                        ),
                    }}
                    goes={[
                        'Its place in launchroom, and its speed and history',
                    ]}
                    kept={['Every file on it. You can add it again later']}
                    expected={storage.name}
                    confirmLabel="Remove storage"
                    processing={busy}
                    onConfirm={() =>
                        void run(destroy(storage.id), {}, () =>
                            setRemoving(false),
                        )
                    }
                />
            )}
        </Page>
    );
}

/** What is wrong and the way out, right under the picture. */
function Problems({
    page,
    busy,
    run,
}: {
    page: PageData;
    busy: boolean;
    run: ReturnType<typeof useStorageAction>['run'];
}) {
    const { storage, can } = page;
    const seen = storage.servers.filter(
        (server) => server.problem !== null && server.connectFailure === null,
    );
    const asks =
        storage.failureReason === 'public' ? storage.servers[0] : undefined;

    return (
        <>
            {storage.status === 'failed' && (
                <Callout
                    tone="error"
                    title="Setup didn’t finish"
                    actions={
                        can.manage &&
                        (asks ? (
                            <PublicAddressButton
                                storage={storage}
                                server={asks}
                            />
                        ) : (
                            <Button
                                size="sm"
                                disabled={busy}
                                onClick={() => run(retry(storage.id))}
                            >
                                Try again
                            </Button>
                        ))
                    }
                >
                    {storage.failure}
                </Callout>
            )}
            {storage.conflict.length > 0 && (
                <Callout
                    tone="error"
                    title={`${storage.name} is connected to ${listNames(storage.conflict)}`}
                    actions={
                        can.manage &&
                        storage.canConfirmShared && (
                            <ConfirmPopover
                                align="start"
                                title="Is this one network share?"
                                consequence="Only confirm this for storage made for several servers, such as NFS. On a normal disk, two servers writing at once destroy the data."
                                confirmLabel="Yes, it’s shared"
                                onConfirm={() => run(confirmShared(storage.id))}
                            >
                                <Button size="sm" variant="outline">
                                    It’s a shared network storage
                                </Button>
                            </ConfirmPopover>
                        )
                    }
                >
                    Two servers writing to one disk destroy its data, so
                    launchroom starts nothing new on it. Disconnect it from one
                    of them.
                </Callout>
            )}
            {seen.map((server) => (
                <Callout
                    key={server.id}
                    tone="error"
                    title={
                        <>
                            {server.problem}
                            {server.since && server.state !== 'ready' && (
                                <span className="font-normal text-muted-foreground">
                                    {' '}
                                    for {shortDuration(server.since)}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        can.manage &&
                        server.asksPublic && (
                            <PublicAddressButton
                                storage={storage}
                                server={server}
                            />
                        )
                    }
                >
                    {server.hint}
                </Callout>
            ))}
            {storage.status === 'detached' && (
                <Callout
                    title={
                        storage.servers.some((server) => server.inUse)
                            ? 'Still in use for a moment'
                            : storage.type === 'network'
                              ? 'Disconnected'
                              : 'Safe to disconnect'
                    }
                >
                    {storage.servers.some((server) => server.inUse)
                        ? 'Leave it connected until this page says it is safe.'
                        : storage.type === 'network'
                          ? 'launchroom doesn’t use it any more. Its files are still on it.'
                          : 'You can take it out or detach it at your provider. Its files are still on it.'}
                </Callout>
            )}
        </>
    );
}

function Details({ page }: { page: PageData }) {
    const { storage } = page;

    return (
        <Section title="Details">
            <dl className="flex flex-col gap-2.5 rounded-xl border bg-card p-5 type-body shadow-card">
                {(storage.address ? [] : storage.servers).map((server) => (
                    <Fact
                        key={server.id}
                        label={
                            storage.servers.length > 1
                                ? `On ${server.name}`
                                : 'Location'
                        }
                    >
                        <Link
                            href={server.href}
                            className="type-mono-small underline-offset-4 hover:underline"
                        >
                            {server.mountPoint ?? server.name}
                        </Link>
                    </Fact>
                ))}
                {storage.type === 'network' && !storage.buckets && (
                    <Fact label="Buckets">Not possible here</Fact>
                )}
                {storage.type === 'network' && !storage.locks && (
                    <Fact label="File locks">Not supported</Fact>
                )}
                {storage.source && !storage.address && (
                    <Fact label="Source">
                        <code className="type-mono-small">
                            {storage.source}
                        </code>
                    </Fact>
                )}
                {storage.model && <Fact label="Model">{storage.model}</Fact>}
                {!storage.address && (
                    <Fact label="Filesystem">{storage.filesystem}</Fact>
                )}
                {page.serial && (
                    <Fact label="Serial">
                        <code className="type-mono-small">{page.serial}</code>
                    </Fact>
                )}
                {page.measuredAt && (
                    <Fact label="Measured">
                        <TimeAgo value={page.measuredAt} />
                    </Fact>
                )}
            </dl>
        </Section>
    );
}

function RenameDialog({
    storage,
    open,
    onOpenChange,
}: {
    storage: PageData['storage'];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm({ name: storage.name });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);
                form.setData('name', storage.name);
                form.clearErrors();
            }}
        >
            <DialogContent>
                <form
                    className="flex flex-col gap-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.patch(update(storage.id).url, {
                            preserveScroll: true,
                            onSuccess: () => onOpenChange(false),
                        });
                    }}
                >
                    <DialogTitle>Rename {storage.name}</DialogTitle>
                    <div className="grid gap-2">
                        <Input
                            aria-label="Name"
                            value={form.data.name}
                            maxLength={64}
                            autoFocus
                            autoComplete="off"
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                        <InputError message={errors.name ?? errors.general} />
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button type="button" variant="ghost">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={
                                form.processing || form.data.name.trim() === ''
                            }
                        >
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
