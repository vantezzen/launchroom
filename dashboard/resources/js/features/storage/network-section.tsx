import { Link, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { Section } from '@/components/patterns/section';
import { StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';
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
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { listNames } from '@/lib/format';
import { cancel, update } from '@/routes/storage/address';
import { connect, disconnect } from '@/routes/storage/servers';
import { NetworkFields } from './network-fields';
import type { NetworkAddress } from './network-fields';
import { PublicAddressButton } from './public-address';
import { useStorageAction } from './request';

type PageData = App.Data.Storage.StorageShowPageData;
type Address = App.Data.Storage.StorageAddressData;
type Seen = App.Data.Storage.StorageServerData;

/** "nas.example.com:/volume1/apps", with the port when it isn't the usual one. */
export function addressLabel({ host, port, path }: Address): string {
    return `${host.includes(':') ? `[${host}]` : host}${port === 2049 ? '' : `:${port}`}:${path}`;
}

function serverStatus(server: Seen): { state: StatusState; label: string } {
    if (server.connecting) {
        return { state: 'progress', label: 'Connecting' };
    }

    if (server.connectFailure !== null) {
        return { state: 'failed', label: 'Not connected' };
    }

    switch (server.state) {
        case 'ready':
            return server.asksPublic
                ? { state: 'warning', label: 'Needs a confirmation' }
                : { state: 'active', label: 'Connected' };
        case null:
            return { state: 'progress', label: 'Checking' };
        case 'missing':
            return { state: 'failed', label: 'No answer' };
        case 'mismatch':
            return { state: 'failed', label: 'Another storage answers' };
        case 'read_only':
            return { state: 'failed', label: 'Read-only' };
        default:
            return { state: 'failed', label: 'Can’t be checked' };
    }
}

/** Where network storage is and which servers use it. */
export function NetworkSection({ page }: { page: PageData }) {
    const { storage, can, connectable } = page;
    const { busy, run } = useStorageAction();
    const [changing, setChanging] = useState(false);
    const address = storage.address;

    if (!address) {
        return null;
    }

    const open =
        page.addressChange !== null && page.addressChange.status !== 'failed';
    const used = storage.servers.filter(
        (server) => !server.connecting && server.connectFailure === null,
    ).length;

    return (
        <Section
            title="Connection"
            actions={
                can.manage &&
                connectable.length > 0 && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy || open}
                            >
                                <Plus aria-hidden="true" />
                                Connect another server
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-64">
                            {connectable.map((server) => (
                                <DropdownMenuItem
                                    key={server.id}
                                    disabled={server.reason !== null}
                                    onSelect={() =>
                                        void run(
                                            connect({
                                                storage: storage.id,
                                                server: server.id,
                                            }),
                                        )
                                    }
                                >
                                    <span className="flex flex-col">
                                        {server.name}
                                        {server.reason && (
                                            <span className="type-small text-muted-foreground">
                                                {server.reason}
                                            </span>
                                        )}
                                    </span>
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )
            }
        >
            <AddressChange page={page} onAgain={() => setChanging(true)} />
            <div className="flex flex-col rounded-xl border bg-card shadow-card">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                    <div className="flex min-w-0 flex-col gap-0.5">
                        <code className="type-mono [overflow-wrap:anywhere]">
                            {addressLabel(address)}
                        </code>
                        <span className="type-small text-muted-foreground">
                            NFS {address.version}
                        </span>
                    </div>
                    {can.manage && !open && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setChanging(true)}
                        >
                            Change address
                        </Button>
                    )}
                </div>
                <ul className="divide-y">
                    {storage.servers.map((server) => (
                        <ServerRow
                            key={server.id}
                            page={page}
                            server={server}
                            canDisconnect={
                                can.manage &&
                                (used > 1 ||
                                    server.connecting ||
                                    server.connectFailure !== null)
                            }
                        />
                    ))}
                </ul>
            </div>
            <ChangeAddressDialog
                key={changing ? 'open' : 'closed'}
                page={page}
                address={
                    page.addressChange?.status === 'failed'
                        ? page.addressChange.to
                        : address
                }
                open={changing}
                onOpenChange={setChanging}
            />
        </Section>
    );
}

function ServerRow({
    page,
    server,
    canDisconnect,
}: {
    page: PageData;
    server: Seen;
    canDisconnect: boolean;
}) {
    const { storage, can } = page;
    const { busy, run } = useStorageAction();
    const { state, label } = serverStatus(server);
    const target = { storage: storage.id, server: server.id };
    const joining = server.connecting || server.connectFailure !== null;

    return (
        <li className="flex min-w-0 flex-col gap-2 px-5 py-3">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span className="flex min-w-0 grow basis-48 flex-col">
                    <Link
                        href={server.href}
                        className="truncate type-body font-medium underline-offset-4 hover:underline"
                    >
                        {server.name}
                    </Link>
                    <span className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {server.mounts
                            ? server.address &&
                              server.address !== storage.address?.host &&
                              `${server.state === 'missing' ? 'Last' : 'Now'} at ${server.address}`
                            : `Mounted at ${server.mountPoint} by the server`}
                    </span>
                </span>
                <StatusPill state={state} label={label} />
                {can.manage &&
                    server.connectFailure !== null &&
                    (server.asksPublic ? (
                        <PublicAddressButton
                            storage={storage}
                            server={server}
                        />
                    ) : (
                        <Button
                            size="sm"
                            disabled={busy}
                            onClick={() => void run(connect(target))}
                        >
                            Try again
                        </Button>
                    ))}
                {canDisconnect && (
                    <ConfirmPopover
                        title={
                            joining
                                ? `Stop connecting ${server.name}?`
                                : `Disconnect ${server.name}?`
                        }
                        consequence={`${server.name} doesn’t use ${storage.name} then. Its files stay.`}
                        confirmLabel={
                            joining ? 'Stop connecting' : 'Disconnect'
                        }
                        onConfirm={() => run(disconnect(target))}
                    >
                        <Button size="sm" variant="ghost" disabled={busy}>
                            {joining ? 'Remove' : 'Disconnect'}
                        </Button>
                    </ConfirmPopover>
                )}
            </div>
            {server.connectFailure !== null && server.problem && (
                <p className="type-small text-status-error">{server.problem}</p>
            )}
        </li>
    );
}

function AddressChange({
    page,
    onAgain,
}: {
    page: PageData;
    onAgain: () => void;
}) {
    const { addressChange: change, storage, can } = page;
    const { busy, run } = useStorageAction();

    if (!change) {
        return null;
    }

    if (change.status === 'failed') {
        return (
            <Callout
                tone="error"
                title={`The address wasn’t changed to ${addressLabel(change.to)}`}
                actions={
                    can.manage &&
                    (change.asksPublic ? (
                        <PublicAddressButton
                            storage={storage}
                            address={change.foundAddress}
                            server={{
                                name: change.server,
                                publicIp: change.publicIp,
                                firewallOff: change.firewallOff,
                            }}
                        />
                    ) : (
                        <Button size="sm" variant="outline" onClick={onAgain}>
                            Try again
                        </Button>
                    ))
                }
            >
                {change.failure}
            </Callout>
        );
    }

    const stopping = change.status === 'stopping';

    return (
        <Callout
            icon={<Spinner />}
            title={
                stopping
                    ? `Changing to ${addressLabel(change.to)}`
                    : `Looking for ${storage.name} at ${addressLabel(change.to)}`
            }
            actions={
                can.manage && (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => void run(cancel(storage.id))}
                    >
                        Cancel
                    </Button>
                )
            }
        >
            <p>
                {!stopping
                    ? `${change.server} checks that the same storage answers there. Services keep running.`
                    : change.waitsFor.length > 0
                      ? `Waiting for ${listNames(change.waitsFor)} to stop. Then ${change.waitsFor.length === 1 ? 'it starts' : 'they start'} again with the new address.`
                      : 'Services start again in a moment.'}
            </p>
            {stopping && change.slow && change.waitsFor.length > 0 && (
                <p>
                    This takes longer than usual. While the old address doesn’t
                    answer, a service on it only stops once it is back or its
                    server restarts.
                </p>
            )}
        </Callout>
    );
}

function ChangeAddressDialog({
    page,
    address,
    open,
    onOpenChange,
}: {
    page: PageData;
    address: Address;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogTitle>Change the address</DialogTitle>
                <ChangeAddressForm
                    page={page}
                    address={address}
                    onDone={() => onOpenChange(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

function ChangeAddressForm({
    page,
    address,
    onDone,
}: {
    page: PageData;
    address: Address;
    onDone: () => void;
}) {
    const { storage } = page;
    const form = useForm<NetworkAddress>({
        host: address.host,
        path: address.path,
        port: String(address.port),
        version: address.version,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const services = storage.services.length;

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.put(update(storage.id).url, {
                    preserveScroll: true,
                    preserveState: true,
                    onSuccess: onDone,
                });
            }}
        >
            <p className="type-body text-muted-foreground">
                Your server first checks that {storage.name} answers there.{' '}
                {services > 0 &&
                    `Then ${services === 1 ? 'the service with data on it stops and starts' : `the ${services} services with data on it stop and start`} again. `}
                No file is moved.
            </p>
            <NetworkFields
                value={form.data}
                errors={errors}
                onChange={(value) => form.setData(value)}
            />
            {services > 0 && (
                <Callout title="Does the storage itself get a new address?">
                    Stop every service on it first, then change it on the
                    storage. Otherwise your servers wait for the old address
                    until they restart.
                </Callout>
            )}
            <InputError message={errors.general} />
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="ghost">
                        Cancel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    disabled={
                        form.processing ||
                        form.data.host.trim() === '' ||
                        form.data.path.trim() === '' ||
                        form.data.port === ''
                    }
                >
                    {form.processing && <Spinner />}
                    Change address
                </Button>
            </DialogFooter>
        </form>
    );
}
