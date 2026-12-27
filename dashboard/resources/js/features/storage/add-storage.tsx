import { useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { DeviceImage } from '@/components/devices/device-image';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { LearnMore } from '@/components/patterns/learn-more';
import { StorageImage } from '@/components/storage/storage-image';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { deviceKind } from '@/features/servers/format';
import { formatBytes } from '@/lib/format';
import { store } from '@/routes/servers/storage';
import { redirect } from '@/routes/server-moves';
import { ConnectNetwork } from './connect-network';
import { useStorageAction } from './request';
import { ServerMoveBody } from './server-move-dialog';

type Host = App.Data.Storage.StorageHostData;
type Found = App.Data.Storage.FoundDiskData;
export type PickedDisk = { host: Host; disk: Found };

/** Stable per disk, for React keys. */
export function diskKey(disk: Found): string {
    return [
        disk.ref.kind,
        disk.ref.device,
        disk.ref.uuid,
        disk.ref.mountPoint,
    ].join(':');
}

/**
 * "Add storage" (D170): the disks and mounts every server found, then what
 * launchroom does with the picked one. `disk` opens on a disk right away.
 */
export function AddStorageDialog({
    servers,
    disk = null,
    open,
    onOpenChange,
}: {
    servers: Host[];
    disk?: PickedDisk | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] gap-6 overflow-y-auto sm:max-w-xl">
                <AddStorage
                    servers={servers}
                    initial={disk}
                    onDone={() => onOpenChange(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

function AddStorage({
    servers,
    initial,
    onDone,
}: {
    servers: Host[];
    initial: PickedDisk | null;
    onDone: () => void;
}) {
    const [picked, setPicked] = useState<PickedDisk | null>(initial);
    const [kind, setKind] = useState<'disk' | 'network'>('disk');

    if (
        picked?.disk.storage != null &&
        (picked.disk.action === 'take_over' ||
            picked.disk.action === 'redirect')
    ) {
        return <TakeOverDisk picked={picked} onDone={onDone} />;
    }

    return picked ? (
        <UseDisk
            picked={picked}
            onBack={initial ? undefined : () => setPicked(null)}
            onDone={onDone}
        />
    ) : (
        <>
            <DialogTitle>Add storage</DialogTitle>
            <DialogDescription className="sr-only">
                Pick a disk of a server or connect network storage.
            </DialogDescription>
            <ChoiceTiles
                label="What do you want to add?"
                columns={2}
                value={kind}
                onChange={setKind}
                options={[
                    {
                        value: 'disk',
                        label: 'Disk on a server',
                        media: <StorageImage type="disk" size={112} />,
                    },
                    {
                        value: 'network',
                        label: 'Network storage',
                        media: <StorageImage type="network" size={112} />,
                    },
                ]}
            />
            {kind === 'disk' ? (
                <PickDisk
                    servers={servers}
                    onPick={setPicked}
                    heading={
                        <p className="type-body text-muted-foreground">
                            Attach a disk at your provider or plug one in. It
                            shows up here within a minute.{' '}
                            <LearnMore page="servers/storage" />
                        </p>
                    }
                />
            ) : (
                <ConnectNetwork servers={servers} onDone={onDone} />
            )}
        </>
    );
}

export function PickDisk({
    servers,
    onPick,
    heading = (
        <>
            <DialogTitle>Add storage</DialogTitle>
            <DialogDescription>
                Attach a disk at your provider, plug one in, or mount a network
                share on the server. It shows up here within a minute.{' '}
                <LearnMore page="servers/storage" />
            </DialogDescription>
        </>
    ),
}: {
    servers: Host[];
    onPick: (picked: PickedDisk) => void;
    heading?: ReactNode;
}) {
    return (
        <>
            <div className="flex flex-col gap-1.5">{heading}</div>
            <ul className="flex min-w-0 flex-col gap-6">
                {servers.map((host) => (
                    <li key={host.id} className="flex min-w-0 flex-col gap-2.5">
                        <span className="flex items-center gap-2.5">
                            <DeviceImage
                                device={deviceKind(host)}
                                status={host.online ? 'online' : 'unreachable'}
                                size={48}
                            />
                            <span className="type-label">{host.name}</span>
                        </span>
                        {host.unavailable !== null ||
                        host.found.length === 0 ? (
                            <p className="rounded-xl border border-dashed px-4 py-3.5 type-small text-muted-foreground">
                                {host.unavailable ??
                                    (host.online
                                        ? 'No other disk or network share found.'
                                        : `Shown again once ${host.name} is back online.`)}
                            </p>
                        ) : (
                            <ul className="divide-y rounded-xl border bg-card">
                                {host.found.map((disk) => (
                                    <FoundRow
                                        key={diskKey(disk)}
                                        disk={disk}
                                        onPick={() => onPick({ host, disk })}
                                    />
                                ))}
                            </ul>
                        )}
                    </li>
                ))}
            </ul>
        </>
    );
}

/** A disk that launchroom knows from another server: its services come along. */
function TakeOverDisk({
    picked: { host, disk },
    onDone,
}: {
    picked: PickedDisk;
    onDone: () => void;
}) {
    const { busy, run } = useStorageAction();
    const name = disk.storageName ?? disk.suggestedName;

    if (disk.action === 'redirect' && disk.move !== null) {
        const args = { move: disk.move, server: host.id };

        return (
            <>
                <DialogTitle>
                    Use {name} on {host.name} instead?
                </DialogTitle>
                <DialogDescription>
                    It was on its way to another server. Its services start on{' '}
                    {host.name}.
                </DialogDescription>
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="ghost">Cancel</Button>
                    </DialogClose>
                    <Button
                        disabled={busy}
                        onClick={() => run(redirect(args), {}, onDone)}
                    >
                        Use it on {host.name}
                    </Button>
                </DialogFooter>
            </>
        );
    }

    return (
        <ServerMoveBody
            moving={{ kind: 'disk', id: disk.storage ?? '', name }}
            target={{ id: host.id, name: host.name }}
            onDone={onDone}
        />
    );
}

function FoundRow({ disk, onPick }: { disk: Found; onPick: () => void }) {
    return (
        <li className="flex min-w-0 items-center gap-3 py-2.5 pr-4 pl-2">
            <StorageImage
                type={disk.type}
                status={disk.action ? 'pending' : 'offline'}
                size={76}
                className={disk.action ? 'opacity-100' : undefined}
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="truncate type-body font-medium">
                    {diskTitle(disk)}
                </span>
                <span className="type-small text-muted-foreground">
                    {disk.reason ??
                        [
                            formatBytes(disk.bytes),
                            disk.action === 'take_over' ||
                            disk.action === 'redirect'
                                ? `${disk.storageName}${disk.from ? ` from ${disk.from}` : ''}`
                                : disk.action === 'fork'
                                  ? `copy of ${disk.storageName}`
                                  : disk.action === 'adopt'
                                    ? 'has launchroom data'
                                    : disk.action === 'format'
                                      ? 'blank'
                                      : disk.filesystem,
                            disk.action !== null &&
                                disk.filesystem !== null &&
                                disk.mountPoint === null &&
                                'not mounted',
                        ]
                            .filter(Boolean)
                            .join(', ')}
                </span>
            </span>
            {disk.action && (
                <Button size="sm" variant="outline" onClick={onPick}>
                    Use
                </Button>
            )}
        </li>
    );
}

/** What someone would recognise it by: where it is mounted, its label, else its model. */
export function diskTitle(disk: Found): string {
    return disk.mountPoint ?? disk.label ?? disk.model ?? disk.name;
}

/** What launchroom does with the disk, per action. */
function explain(
    { host, disk }: PickedDisk,
    name: string,
): { title: string; line: string; confirm: string } {
    const kind = disk.type === 'network' ? 'network storage' : 'disk';
    // Nothing has to be mounted or written to the fstab for these.
    const connects =
        disk.mountPoint === null
            ? ` launchroom connects it whenever ${host.name} starts.`
            : '';

    switch (disk.action) {
        case 'format':
            return {
                title: `Set up the new disk on ${host.name}`,
                line: 'launchroom formats it with ext4 and connects it whenever the server starts.',
                confirm: 'Format and use',
            };
        case 'adopt':
            return {
                title: `Use this disk on ${host.name}`,
                line: `It already holds data from launchroom. Nothing on it is deleted or changed.${connects}`,
                confirm: 'Use this disk',
            };
        case 'fork':
            return {
                title: `Use this copy on ${host.name}`,
                line: `It is a copy of ${disk.storageName}, which still runs${disk.from ? ` on ${disk.from}` : ''}. launchroom keeps the files on the copy and uses it as its own storage. No services are started from it.`,
                confirm: 'Use as a separate storage',
            };
        case 'join':
            return {
                title: `Use ${name} on ${host.name} too`,
                line: 'Another server already uses this network storage. Both get their own folders on it.',
                confirm: 'Use it here too',
            };
        default:
            return {
                title: `Use this ${kind} on ${host.name}`,
                line: `Files already on it stay. launchroom keeps its data in its own folder${disk.mountPoint ? ` in ${disk.mountPoint}` : ''}.${connects}`,
                confirm: `Use this ${kind}`,
            };
    }
}

export function UseDisk({
    picked,
    onBack,
    onDone,
    title: Title = DialogTitle,
    description: Description = DialogDescription,
}: {
    picked: PickedDisk;
    onBack?: () => void;
    onDone: () => void;
    /** Plain elements outside a dialog (the design gallery). */
    title?: React.ElementType;
    description?: React.ElementType;
}) {
    const { host, disk } = picked;
    const form = useForm({
        name: disk.suggestedName,
        confirmName: '',
        temporaryAck: false,
    });
    const text = explain(picked, disk.suggestedName);
    const formats = disk.action === 'format';
    const joins = disk.action === 'join';
    const ready =
        form.data.name.trim() !== '' &&
        (!formats || form.data.confirmName.trim() === disk.name) &&
        (!disk.askTemporary || form.data.temporaryAck);
    const errors = form.errors as Record<string, string | undefined>;
    const other = Object.entries(errors).find(
        ([field]) => !['name', 'confirmName', 'temporaryAck'].includes(field),
    )?.[1];

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            action: disk.action,
            name: data.name.trim(),
            found: disk.ref,
            confirmName: formats ? data.confirmName.trim() : null,
            temporaryAck: data.temporaryAck,
        }));
        form.post(store(host.id).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
        });
    };

    return (
        <form onSubmit={submit} className="flex min-w-0 flex-col gap-6">
            <div className="flex flex-col gap-1.5">
                <Title className="type-heading">{text.title}</Title>
                <Description className="type-body text-muted-foreground">
                    {text.line}
                </Description>
            </div>
            <div className="flex min-w-0 flex-col items-center rounded-xl border bg-recessed px-4 pt-1 pb-4 text-center">
                <StorageImage type={disk.type} status="online" size={184} />
                <span className="max-w-full truncate type-heading tabular-nums">
                    {formatBytes(disk.bytes)}
                </span>
                <span className="max-w-full type-small [overflow-wrap:anywhere] text-muted-foreground">
                    {[
                        disk.label && `“${disk.label}”`,
                        disk.model,
                        disk.source ?? disk.name,
                        disk.serial && `Serial ${disk.serial}`,
                    ]
                        .filter(Boolean)
                        .join(', ')}
                </span>
            </div>
            {!joins && (
                <div className="grid gap-2">
                    <Label htmlFor="storage-name">Name</Label>
                    <Input
                        id="storage-name"
                        value={form.data.name}
                        maxLength={63}
                        autoComplete="off"
                        onChange={(event) =>
                            form.setData('name', event.target.value)
                        }
                    />
                    <InputError message={errors.name} />
                </div>
            )}
            {disk.askTemporary && (
                <label className="flex items-start gap-2.5 type-body">
                    <Checkbox
                        className="mt-0.5"
                        checked={form.data.temporaryAck}
                        onCheckedChange={(checked) =>
                            form.setData('temporaryAck', checked === true)
                        }
                    />
                    <span>
                        This disk keeps its data when the server stops
                        <span className="block type-small text-muted-foreground">
                            Some providers include a temporary disk that they
                            empty. Check there if you’re not sure.
                        </span>
                        <InputError message={errors.temporaryAck} />
                    </span>
                </label>
            )}
            {formats && (
                <div className="grid gap-2">
                    <Label htmlFor="storage-confirm">
                        Type{' '}
                        <span className="type-mono-small">{disk.name}</span> to
                        format it
                    </Label>
                    <Input
                        id="storage-confirm"
                        value={form.data.confirmName}
                        autoComplete="off"
                        spellCheck={false}
                        className="font-mono"
                        onChange={(event) =>
                            form.setData('confirmName', event.target.value)
                        }
                    />
                    <p className="type-small text-muted-foreground">
                        The server checks first that the disk is blank and stops
                        if it isn’t.
                    </p>
                    <InputError message={errors.confirmName} />
                </div>
            )}
            <InputError message={other} />
            <DialogFooter className="gap-2">
                {onBack ? (
                    <Button
                        type="button"
                        variant="ghost"
                        className="sm:mr-auto"
                        onClick={onBack}
                    >
                        <ArrowLeft aria-hidden="true" /> Back
                    </Button>
                ) : (
                    <DialogClose asChild>
                        <Button type="button" variant="ghost">
                            Cancel
                        </Button>
                    </DialogClose>
                )}
                <Button type="submit" disabled={!ready || form.processing}>
                    {form.processing && <Spinner />}
                    {text.confirm}
                </Button>
            </DialogFooter>
        </form>
    );
}
