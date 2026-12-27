import { router } from '@inertiajs/react';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { toast } from 'sonner';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { StorageImage } from '@/components/storage/storage-image';
import { Button } from '@/components/ui/button';
import { DialogFooter } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { RequestFailed, requestJson } from '@/lib/http';
import { store } from '@/routes/servers/network-storage';
import { confirmPublic, destroy, setup as setupRoute } from '@/routes/storage';
import { connect } from '@/routes/storage/servers';
import { NetworkFields, NFS_PORT } from './network-fields';
import type { NetworkAddress } from './network-fields';
import { PublicAddressText } from './public-address';

type Host = App.Data.Storage.StorageHostData;
export type NetworkSetup = App.Data.Storage.NetworkSetupData;
export type NetworkForm = NetworkAddress & { name: string; server: string };

/** Which field a refusal of the server belongs to; the rest is about the folder. */
const HOST_REASONS = ['unreachable', 'denied', 'address', 'version'];

/** "Network storage" of the Add storage dialog: the form, the server's look at it, and its questions. */
export function ConnectNetwork({
    servers,
    onDone,
}: {
    servers: Host[];
    onDone: () => void;
}) {
    const usable = servers.filter(
        (host) => host.online && host.networkUnavailable === null,
    );
    const [form, setForm] = useState<NetworkForm>({
        name: 'network-storage',
        server: usable[0]?.id ?? '',
        host: '',
        path: '',
        port: NFS_PORT,
        version: '4.2',
    });
    const [started, setStarted] = useState<NetworkSetup | null>(null);
    const [sending, setSending] = useState(false);
    const [errors, setErrors] = useState<Record<string, string | undefined>>(
        {},
    );
    const { data } = useQuery({
        queryKey: ['network-storage-setup', started?.id],
        queryFn: ({ signal }) =>
            requestJson<NetworkSetup>(
                'get',
                setupRoute(started?.id ?? '').url,
                undefined,
                signal,
            ),
        enabled: started?.status === 'setting_up',
        refetchInterval: (query) =>
            query.state.data?.status === 'setting_up' ||
            query.state.data === undefined
                ? 1500
                : false,
        staleTime: 0,
        gcTime: 0,
    });
    const setup =
        started?.status === 'setting_up' && data?.id === started.id
            ? data
            : started;

    // A try that failed is only kept while this form is open.
    const left = useRef<NetworkSetup | null>(null);

    useEffect(() => {
        left.current = setup;
    }, [setup]);
    useEffect(
        () => () => {
            if (left.current?.status === 'failed') {
                void requestJson('delete', destroy(left.current.id).url).catch(
                    () => undefined,
                );
            }
        },
        [],
    );

    const status = setup?.status;
    const href = setup?.href;

    useEffect(() => {
        if (status === 'ready' && href) {
            toast.success('Your network storage is ready.');
            onDone();
            router.visit(href);
        }
    }, [status, href, onDone]);

    const send = async (url: string, body: object = {}): Promise<void> => {
        setSending(true);
        setErrors({});

        try {
            setStarted(await requestJson<NetworkSetup>('post', url, body));
        } catch (error) {
            setErrors(
                error instanceof RequestFailed
                    ? { [error.field ?? 'general']: error.message }
                    : { general: 'The request failed. Try again in a moment.' },
            );
        } finally {
            setSending(false);
        }
    };

    const submit = (adopt = false) =>
        send(store(form.server).url, {
            name: form.name.trim(),
            host: form.host.trim(),
            path: form.path.trim(),
            port: Number(form.port),
            version: form.version,
            replaces: setup?.status === 'failed' ? setup.id : null,
            adopt,
        });

    return (
        <ConnectNetworkView
            servers={servers}
            form={form}
            setup={setup}
            sending={sending}
            errors={errors}
            onChange={(next) => {
                setForm(next);
                setErrors({});
            }}
            onSubmit={() => void submit()}
            onAdopt={() => void submit(true)}
            onConfirm={() => setup && void send(confirmPublic(setup.id).url)}
            onJoin={() =>
                setup?.joinId &&
                void send(
                    connect({ storage: setup.joinId, server: form.server }).url,
                    { found: setup.id },
                )
            }
            onEdit={() => {
                // Back to the form with its values; the next try replaces this one.
                setStarted((now) =>
                    setup ? { ...setup, reason: 'edit', message: null } : now,
                );
            }}
        />
    );
}

export function ConnectNetworkView({
    servers,
    form,
    setup,
    sending,
    errors,
    onChange,
    onSubmit,
    onAdopt,
    onConfirm,
    onJoin,
    onEdit,
}: {
    servers: Host[];
    form: NetworkForm;
    setup: NetworkSetup | null;
    sending: boolean;
    errors: Record<string, string | undefined>;
    onChange: (form: NetworkForm) => void;
    onSubmit: () => void;
    onAdopt: () => void;
    onConfirm: () => void;
    onJoin: () => void;
    onEdit: () => void;
}) {
    const host = servers.find((item) => item.id === form.server);
    const server = host?.name ?? 'your server';
    const usable = servers.some(
        (item) => item.online && item.networkUnavailable === null,
    );
    const failed = setup?.status === 'failed' ? setup : null;
    const general = (
        <InputError
            message={
                errors.general ??
                Object.entries(errors).find(
                    ([field]) =>
                        ![
                            'name',
                            'host',
                            'path',
                            'port',
                            'version',
                            'general',
                        ].includes(field),
                )?.[1]
            }
        />
    );

    if (!usable) {
        return (
            <Callout title="No server can connect network storage right now">
                {servers.map((item) => (
                    <p key={item.id}>
                        {item.networkUnavailable ?? `${item.name} is offline`}
                    </p>
                ))}
            </Callout>
        );
    }

    if (setup?.status === 'setting_up') {
        return (
            <div
                role="status"
                className="flex flex-col items-center gap-1 rounded-xl border bg-recessed px-4 pt-1 pb-6 text-center"
            >
                <StorageImage type="network" status="busy" size={184} />
                <span className="flex items-center gap-2 type-heading">
                    <Spinner /> Setting up {form.name}
                </span>
                <span className="max-w-sm type-small text-muted-foreground">
                    {server} looks for it and tries writing to the folder. You
                    can close this, it goes on.
                </span>
            </div>
        );
    }

    if (failed?.reason === 'public') {
        return (
            <div className="flex flex-col gap-4">
                <p className="type-heading">
                    {failed.address ?? form.host} is a public address
                </p>
                <PublicAddressText
                    server={server}
                    publicIp={failed.publicIp}
                    firewallOff={failed.firewallOff}
                />
                {general}
                <DialogFooter className="gap-2">
                    <Button variant="ghost" onClick={onEdit}>
                        Change the address
                    </Button>
                    <Button disabled={sending} onClick={onConfirm}>
                        {sending && <Spinner />}
                        Use this storage
                    </Button>
                </DialogFooter>
            </div>
        );
    }

    if (failed && (failed.joinId !== null || failed.canAdopt)) {
        const joins = failed.joinId !== null;

        return (
            <div className="flex flex-col gap-4">
                <p className="type-heading">
                    {joins
                        ? `This folder is ${failed.joinName}`
                        : 'This folder has data from launchroom'}
                </p>
                <p className="type-body text-muted-foreground">
                    {joins
                        ? `Another server already uses it. ${server} can use it too, with its own folders on it.`
                        : 'It belonged to a storage you removed. Nothing on it is deleted or changed.'}
                </p>
                {general}
                <DialogFooter className="gap-2">
                    <Button variant="ghost" onClick={onEdit}>
                        Use another folder
                    </Button>
                    <Button
                        disabled={sending}
                        onClick={joins ? onJoin : onAdopt}
                    >
                        {sending && <Spinner />}
                        {joins ? `Connect ${server}` : 'Use it with its data'}
                    </Button>
                </DialogFooter>
            </div>
        );
    }

    const refused = failed?.message
        ? {
              [HOST_REASONS.includes(failed.reason ?? '')
                  ? 'host'
                  : failed.reason === 'failed'
                    ? 'general'
                    : 'path']: failed.message,
          }
        : {};
    const shown = { ...refused, ...errors };
    const ready =
        form.name.trim() !== '' &&
        form.host.trim() !== '' &&
        form.path.trim() !== '' &&
        form.port !== '' &&
        form.server !== '';

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event: FormEvent) => {
                event.preventDefault();
                onSubmit();
            }}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="network-name">Name</Label>
                    <Input
                        id="network-name"
                        value={form.name}
                        maxLength={63}
                        autoComplete="off"
                        onChange={(event) =>
                            onChange({ ...form, name: event.target.value })
                        }
                    />
                    <InputError message={shown.name} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="network-server">Server</Label>
                    <Select
                        value={form.server}
                        onValueChange={(value) =>
                            onChange({ ...form, server: value })
                        }
                    >
                        <SelectTrigger id="network-server" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {servers.map((item) => (
                                <SelectItem
                                    key={item.id}
                                    value={item.id}
                                    disabled={
                                        !item.online ||
                                        item.networkUnavailable !== null
                                    }
                                >
                                    {item.networkUnavailable ??
                                        (item.online
                                            ? item.name
                                            : `${item.name} is offline`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>
            <NetworkFields
                value={form}
                errors={shown}
                onChange={(address) => onChange({ ...form, ...address })}
            />
            <div className="flex flex-col gap-1 rounded-xl bg-recessed px-4 py-3 type-small text-muted-foreground">
                <span className="font-medium text-foreground">
                    On the storage device
                </span>
                <span>
                    Turn on NFS and allow {server} to read and write this
                    folder, without user mapping (often called no_root_squash or
                    “no mapping”).
                </span>
            </div>
            <InputError message={shown.general} />
            {!shown.general && general}
            <DialogFooter className="items-center gap-3">
                <p className="type-small text-muted-foreground sm:mr-auto">
                    Using Windows shares (SMB)? Mount the share on the server
                    first, then it shows up here.
                </p>
                <Button type="submit" disabled={!ready || sending}>
                    {sending && <Spinner />}
                    Connect
                </Button>
            </DialogFooter>
        </form>
    );
}
