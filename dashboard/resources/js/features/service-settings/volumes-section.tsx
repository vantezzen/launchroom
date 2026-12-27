import { Link, useForm } from '@inertiajs/react';
import { formatBytes, listNames } from '@/lib/format';
import {
    Server as Servers,
    ArrowRight,
    FolderInput,
    HardDrive,
    MoreHorizontal,
    Plus,
    ShieldAlert,
    ShieldCheck,
    ShieldQuestion,
    Trash2,
} from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/patterns/empty-state';
import { StatusPill } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { RemoteAccessButton } from '@/features/remote-access/remote-access';
import { useServiceBackups } from '@/features/backups/use-service-backups';
import { VolumeBackupSwitch } from '@/features/backups/volume-backup-switch';
import { ServiceDiskGrowth } from '@/features/storage/disk-growth';
import { MoveStorageDialog } from '@/features/storage/move-dialog';
import {
    HandoverPanel,
    TakeoverNotes,
} from '@/features/storage/handover-panel';
import { StorageMovePanel } from '@/features/storage/move-panel';
import { ServiceStorageSuggestion } from '@/features/storage/suggestion';
import { VolumeAccessDialog } from '@/features/storage/volume-access-dialog';
import { ServerMoveDialog } from '@/features/storage/server-move-dialog';
import { StoragePicker } from '@/features/storage/storage-picker';
import { StorageImage } from '@/components/storage/storage-image';
import { useLiveProps } from '@/hooks/use-live-props';
import { show as showStorage } from '@/routes/storage';
import { show as showBuiltIn } from '@/routes/storage/servers';
import { deviceStatus } from '@/features/servers/format';
import { cn } from '@/lib/utils';
import services from '@/routes/projects/services';
import { destroy, store, update } from '@/routes/projects/services/volumes';
import {
    applyAfterSave,
    DialogSave,
    SettingsPage,
    useSettingsPage,
    submitterApplies,
} from './section';
import type { SettingsContext } from './settings-context';
import { CopyButton } from '@/components/copy-button';
import { DeviceStage } from '@/components/devices/device-stage';
import { grammar } from '@/types/grammar.generated';

type Volume = App.Data.Canvas.VolumeData;

/** Backup protection as one word + icon + one line (docs/14 §3). */
function protection(backup: App.Data.Backups.ServiceBackupStatusData | null): {
    icon: ReactNode;
    title: string;
    detail: ReactNode;
    tone: string;
} {
    if (!backup || backup.status === 'unconfigured') {
        return {
            icon: <ShieldQuestion className="size-4" />,
            title: 'Not backed up yet',
            detail: 'Add a backup destination in Settings → Backups.',
            tone: 'text-muted-foreground',
        };
    }

    switch (backup.status) {
        case 'ok':
        case 'running':
            return {
                icon: <ShieldCheck className="size-4" />,
                title:
                    backup.status === 'running'
                        ? 'Backing up now'
                        : 'Protected',
                detail: backup.lastSuccessfulAt ? (
                    <>
                        Last snapshot{' '}
                        <TimeAgo value={backup.lastSuccessfulAt} />
                    </>
                ) : (
                    'First snapshot on the way'
                ),
                tone: 'text-status-ok',
            };
        case 'stale':
        case 'failing':
            return {
                icon: <ShieldAlert className="size-4" />,
                title:
                    backup.status === 'failing'
                        ? 'Backups failing'
                        : 'Backup is overdue',
                detail: backup.lastSuccessfulAt ? (
                    <>
                        Last good one{' '}
                        <TimeAgo value={backup.lastSuccessfulAt} />
                    </>
                ) : (
                    (backup.lastError ?? 'No snapshot yet')
                ),
                tone: 'text-status-progress',
            };
        default:
            return {
                icon: <ShieldQuestion className="size-4" />,
                title: 'No snapshot yet',
                detail: backup.nextRunAt ? (
                    <>
                        First one <TimeAgo value={backup.nextRunAt} />
                    </>
                ) : (
                    'Scheduled with your backup plan'
                ),
                tone: 'text-muted-foreground',
            };
    }
}

/**
 * A volume as an object: where it is mounted, the server that holds it
 * (device with its LED), how big it is, and whether backups protect it,
 * with the way into its Backups settings.
 */
function VolumeCard({
    volume,
    context,
    canChange,
    onChange,
    onRemove,
    onAccess,
}: {
    volume: Volume;
    context: SettingsContext;
    canChange: boolean;
    onChange: () => void;
    onRemove: () => void;
    onAccess: () => void;
}) {
    const placed = volume.server !== null;
    const backups = useServiceBackups(
        {
            project: context.route[0],
            environment: context.route[1],
            service: context.route[2],
        },
        placed,
    );
    const turnedOff =
        backups.data?.volumes.find((item) => item.id === volume.id)
            ?.backupEnabled === false;
    const guard = turnedOff
        ? {
              icon: <ShieldQuestion className="size-4" />,
              title: 'Not backed up',
              detail: 'Turned off for this volume',
              tone: 'text-muted-foreground',
          }
        : protection(context.node.backup);
    const backupsHref = services.section({
        project: context.route[0],
        environment: context.route[1],
        service: context.route[2],
        section: 'backups',
    }).url;

    return (
        <li className="overflow-hidden rounded-xl border bg-card shadow-card">
            <div className="grid @lg/page:grid-cols-[200px_minmax(0,1fr)]">
                {placed ? (
                    volume.storageType !== 'own' ? (
                        <div className="flex h-full min-h-[150px] items-end justify-center bg-recessed pb-1">
                            <StorageImage
                                type={volume.storageType}
                                size={168}
                                status={
                                    volume.storageProblem
                                        ? 'offline'
                                        : volume.serverStatus
                                          ? deviceStatus(volume.serverStatus)
                                          : 'online'
                                }
                            />
                        </div>
                    ) : (
                        <DeviceStage
                            device={volume.serverDevice?.kind ?? 'unknown'}
                            status={
                                volume.serverStatus
                                    ? deviceStatus(volume.serverStatus)
                                    : 'online'
                            }
                            className="h-full min-h-[150px]"
                        >
                            <span className="flex size-10 items-center justify-center rounded-[10px] border bg-card text-foreground shadow-card">
                                <HardDrive
                                    aria-hidden="true"
                                    className="size-5"
                                />
                            </span>
                        </DeviceStage>
                    )
                ) : (
                    <div className="flex min-h-[150px] items-center justify-center bg-recessed">
                        <span className="flex size-12 items-center justify-center rounded-xl border border-dashed border-signal bg-signal-soft text-signal">
                            <HardDrive aria-hidden="true" className="size-6" />
                        </span>
                    </div>
                )}
                <div className="flex min-w-0 flex-col">
                    <div className="flex items-start justify-between gap-3 px-5 pt-4 pb-3">
                        <div className="flex min-w-0 flex-col gap-1">
                            <span className="type-small text-muted-foreground">
                                Mounted at
                            </span>
                            <span className="flex min-w-0 items-center">
                                <code className="truncate type-mono text-[15px] font-medium">
                                    {volume.mountPath}
                                </code>
                                <CopyButton
                                    value={volume.mountPath}
                                    label="mount path"
                                />
                            </span>
                        </div>
                        <div className="flex shrink-0 items-center gap-1">
                            <VolumeState volume={volume} />
                            {canChange && !volume.removing && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            variant="ghost"
                                            size="icon-sm"
                                            aria-label={`Options for ${volume.mountPath}`}
                                        >
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem onSelect={onChange}>
                                            <FolderInput /> Change mount path
                                        </DropdownMenuItem>
                                        {volume.sharedStorage && placed && (
                                            <DropdownMenuItem
                                                onSelect={onAccess}
                                            >
                                                <Servers />{' '}
                                                {volume.severalServers
                                                    ? 'Use on one server'
                                                    : 'Use on several servers'}
                                            </DropdownMenuItem>
                                        )}
                                        <DropdownMenuItem
                                            variant="destructive"
                                            onSelect={onRemove}
                                        >
                                            <Trash2 /> Remove volume
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                    </div>
                    {volume.storageProblem && !volume.removing && (
                        <p className="-mt-1 px-5 pb-3 type-small text-status-progress">
                            {volume.storageProblem}.
                        </p>
                    )}
                    {volume.severalServers && !volume.removing && (
                        <p className="-mt-1 px-5 pb-3 type-small text-muted-foreground">
                            Replicas on {volume.server} can use it at the same
                            time.
                        </p>
                    )}
                    {volume.sharedWith.length > 0 && !volume.removing && (
                        <p className="-mt-1 px-5 pb-3 type-small text-muted-foreground">
                            Also used by {listNames(volume.sharedWith)}.
                        </p>
                    )}
                    {volume.deployedMountPath && !volume.removing && (
                        <p className="-mt-1 px-5 pb-3 type-small text-muted-foreground">
                            Running containers still use{' '}
                            <code className="type-mono-small">
                                {volume.deployedMountPath}
                            </code>{' '}
                            until you deploy.
                        </p>
                    )}
                    <dl className="grid flex-1 divide-y border-t @md/page:grid-cols-2 @md/page:divide-x @md/page:divide-y-0">
                        <div className="flex flex-col gap-1 px-5 py-3.5">
                            <dt className="type-small text-muted-foreground">
                                Size
                            </dt>
                            <dd className="type-heading tabular-nums">
                                {volume.sizeBytes !== null
                                    ? formatBytes(volume.sizeBytes)
                                    : '—'}
                            </dd>
                            <dd className="type-small text-muted-foreground">
                                {volume.sizeBytes === null ? (
                                    'Measured once the server reports it'
                                ) : volume.storageId && volume.storageName ? (
                                    <>
                                        On{' '}
                                        <Link
                                            href={showStorage(volume.storageId)}
                                            className="text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                        >
                                            {volume.storageName}
                                        </Link>
                                    </>
                                ) : volume.serverId ? (
                                    <>
                                        On the server’s{' '}
                                        <Link
                                            href={showBuiltIn(volume.serverId)}
                                            className="text-foreground underline decoration-border-strong underline-offset-4 hover:decoration-foreground"
                                        >
                                            built-in disk
                                        </Link>
                                    </>
                                ) : (
                                    'On the server’s built-in disk'
                                )}
                            </dd>
                        </div>
                        <div className="flex flex-col gap-1 px-5 py-3.5">
                            <dt className="type-small text-muted-foreground">
                                Backups
                            </dt>
                            <dd
                                className={cn(
                                    'flex items-center gap-1.5 type-body font-medium',
                                    guard.tone,
                                )}
                            >
                                <span aria-hidden="true">{guard.icon}</span>
                                <span className="text-foreground">
                                    {guard.title}
                                </span>
                            </dd>
                            <dd className="truncate type-small text-muted-foreground">
                                {guard.detail}
                            </dd>
                        </div>
                    </dl>
                    {placed && !volume.removing && (
                        <VolumeBackupSwitch
                            serviceRef={{
                                project: context.route[0],
                                environment: context.route[1],
                                service: context.route[2],
                            }}
                            volumeId={volume.id}
                        />
                    )}
                    <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 border-t px-5 py-2.5">
                        <span className="type-small text-muted-foreground">
                            {volume.removing
                                ? `The next deploy stops mounting it. The files stay on ${volume.server} until the volume is deleted.`
                                : placed
                                  ? `Kept on ${volume.storageName ? `${volume.storageName}, connected to ${volume.server},` : volume.server} across deploys.`
                                  : 'Created on the server the next deploy picks.'}
                        </span>
                        <span className="flex shrink-0 items-center gap-3">
                            {placed && !volume.removing && (
                                <RemoteAccessButton
                                    serviceRef={{
                                        project: context.route[0],
                                        environment: context.route[1],
                                        service: context.route[2],
                                    }}
                                    kind="volume"
                                    volume={volume.id}
                                    variant="ghost"
                                    size="sm"
                                    className="-my-1 h-7 px-2 type-small"
                                />
                            )}
                            <Link
                                href={backupsHref}
                                only={['panel']}
                                preserveState
                                preserveScroll
                                className="inline-flex shrink-0 items-center gap-1 type-small font-medium text-signal underline-offset-4 hover:underline"
                            >
                                Backups
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            </Link>
                        </span>
                    </div>
                </div>
            </div>
        </li>
    );
}

/** In use, staged (new, moved, removed) as a pill with a word. */
function VolumeState({ volume }: { volume: Volume }) {
    if (volume.removing) {
        return (
            <StatusPill state="staged" label="Removed with the next deploy" />
        );
    }

    if (volume.server === null) {
        return <StatusPill state="staged" label="With the next deploy" />;
    }

    if (volume.deployedMountPath) {
        return <StatusPill state="staged" label="Moves with the next deploy" />;
    }

    if (volume.storageProblem) {
        return (
            <StatusPill
                state="warning"
                label={`Waiting for ${volume.storageName}`}
            />
        );
    }

    return <StatusPill state="active" label="In use" />;
}

/**
 * A new mount path for a volume. The files stay in the volume; the next
 * deploy mounts it at the new path (staged, docs/14 §9.12).
 */
function ChangeVolumeDialog({
    context,
    volume,
    onOpenChange,
}: {
    context: SettingsContext;
    volume: Volume | null;
    onOpenChange: (open: boolean) => void;
}) {
    // Keyed by the volume: the form starts from its current path.
    const form = useForm({ mountPath: volume?.mountPath ?? '' });
    const path = form.data.mountPath.trim();
    const valid = grammar.containerPath.test(path);

    const save = (apply: boolean) => {
        if (!volume) {
            return;
        }

        form.transform((data) => ({ mountPath: data.mountPath.trim() }));
        form.patch(update([...context.route, volume.id]).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                onOpenChange(false);
                applyAfterSave(context.route, apply);
            },
        });
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(submitterApplies(event));
    };

    return (
        <Dialog open={volume !== null} onOpenChange={onOpenChange}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-1.5">
                        <DialogTitle>Change mount path</DialogTitle>
                        <DialogDescription>
                            The files stay in the volume. After the next deploy,{' '}
                            {context.node.name} finds them at the new path.
                        </DialogDescription>
                    </div>
                    <div className="flex flex-col gap-2">
                        <label
                            htmlFor="volume-new-mount-path"
                            className="type-label"
                        >
                            Mount path
                        </label>
                        <Input
                            id="volume-new-mount-path"
                            autoFocus
                            value={form.data.mountPath}
                            onChange={(event) =>
                                form.setData('mountPath', event.target.value)
                            }
                            autoComplete="off"
                            spellCheck={false}
                            className="h-11 font-mono text-[15px]"
                            aria-invalid={
                                path !== '' && !valid ? true : undefined
                            }
                        />
                        <InputError message={form.errors.mountPath} />
                        {path !== '' && !valid && !form.errors.mountPath && (
                            <p className="type-small text-status-progress">
                                An absolute path inside the container, like
                                /app/data.
                            </p>
                        )}
                    </div>
                    <DialogSave
                        route={context.route}
                        name={context.node.name}
                        stages="restart"
                        disabled={!valid || path === volume?.mountPath}
                        busy={form.processing}
                        onCancel={() => onOpenChange(false)}
                        onSave={save}
                    />
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Removes a volume. One that was never created goes right away; one that
 * holds files is removed with the next deploy, after typing its path, and
 * then kept on its server until it is deleted (docs/05 §1.1).
 */
function RemoveVolumeDialog({
    context,
    volume,
    onOpenChange,
}: {
    context: SettingsContext;
    volume: Volume | null;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm({ confirm: '' });
    const placed = volume?.server != null;
    const ready = !placed || form.data.confirm.trim() === volume?.mountPath;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (!volume) {
            return;
        }

        form.transform((data) => ({ confirm: data.confirm.trim() }));
        form.delete(destroy([...context.route, volume.id]).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    const error =
        form.errors.confirm ??
        (form.errors as Record<string, string | undefined>).volume;

    return (
        <Dialog open={volume !== null} onOpenChange={onOpenChange}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-1.5">
                        <DialogTitle>
                            Remove{' '}
                            <code className="type-mono">
                                {volume?.mountPath}
                            </code>
                            ?
                        </DialogTitle>
                        <DialogDescription>
                            {placed
                                ? `${context.node.name} keeps it until you deploy. You can discard the change before that.`
                                : 'It was never created, so no files are lost.'}
                        </DialogDescription>
                    </div>
                    {placed && (
                        <ul className="flex flex-col gap-2 rounded-xl bg-recessed p-4 type-small text-muted-foreground">
                            <li>
                                After the deploy, files written to{' '}
                                <code className="type-mono-small">
                                    {volume?.mountPath}
                                </code>{' '}
                                are reset with each deploy.
                            </li>
                            <li>
                                The volume stays on {volume?.server} for the
                                retention period (7 days by default), then it is
                                deleted. If it was backed up, an owner or admin
                                allows the deletion on the server page.
                            </li>
                            {volume && volume.sharedWith.length > 0 && (
                                <li>
                                    {listNames(volume.sharedWith)}{' '}
                                    {volume.sharedWith.length === 1
                                        ? 'stops'
                                        : 'stop'}{' '}
                                    using it with the same deploy.
                                </li>
                            )}
                            <li>Snapshots stay in your backup destination.</li>
                        </ul>
                    )}
                    {placed && (
                        <div className="flex flex-col gap-2">
                            <label
                                htmlFor="volume-remove-confirm"
                                className="type-label"
                            >
                                Type{' '}
                                <span className="type-mono-small">
                                    {volume?.mountPath}
                                </span>{' '}
                                to confirm
                            </label>
                            <Input
                                id="volume-remove-confirm"
                                value={form.data.confirm}
                                onChange={(event) =>
                                    form.setData('confirm', event.target.value)
                                }
                                autoComplete="off"
                                spellCheck={false}
                                className="font-mono"
                            />
                        </div>
                    )}
                    <InputError message={error} />
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing || !ready}
                        >
                            {placed
                                ? 'Remove with next deploy'
                                : 'Remove volume'}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Where apps of a framework usually keep data. */
function suggestions(
    context: SettingsContext,
): { path: string; label: string }[] {
    const framework = (
        context.settings.detected?.framework ?? context.node.logo
    ).toLowerCase();
    const list: { path: string; label: string }[] = [];

    if (framework.includes('laravel') || framework.includes('php')) {
        list.push({ path: '/app/storage', label: 'Laravel storage' });
    }

    if (framework.includes('rails') || framework.includes('ruby')) {
        list.push({ path: '/rails/storage', label: 'Active Storage' });
    }

    if (framework.includes('django') || framework.includes('python')) {
        list.push({ path: '/app/media', label: 'Uploaded media' });
    }

    list.push(
        { path: '/app/data', label: 'SQLite or app data' },
        { path: '/app/uploads', label: 'Uploads' },
    );

    return list.filter(
        (item) =>
            !context.settings.volumes.some(
                (volume) => volume.mountPath === item.path,
            ),
    );
}

/**
 * The guided create flow: pick where your app writes (suggestions from
 * the framework) or type a path, see what changes (one replica, pinned to
 * a server, backed up), then add it. Staged until the next deploy.
 */
function AddVolumeDialog({
    context,
    open,
    onOpenChange,
}: {
    context: SettingsContext;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const form = useForm<{ mountPath: string; storage: string | null }>({
        mountPath: '',
        storage: null,
    });
    const path = form.data.mountPath.trim();
    const valid = grammar.containerPath.test(path);
    const replicas = context.settings.scaling.replicas;
    const picks = suggestions(context);

    const resetForm = useEffectEvent(() => {
        form.reset();
        form.clearErrors();
    });

    useEffect(() => {
        if (!open) {
            resetForm();
        }
    }, [open]);

    const save = (apply: boolean) =>
        form.post(store(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                onOpenChange(false);
                applyAfterSave(context.route, apply);
            },
        });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(submitterApplies(event));
    };

    const consequences = [
        {
            title: 'One replica, next to its data',
            detail:
                replicas > 1
                    ? `${context.node.name} runs ${replicas} replicas now. With a volume it runs as one.`
                    : `${context.node.name} keeps running as one replica.`,
            warn: replicas > 1,
        },
        {
            title: 'Stays on one server',
            detail: 'The next deploy picks a server, and the service stays there.',
            warn: false,
        },
        {
            title: 'Backed up as snapshots',
            detail: 'Sent to your backup destination on the same schedule as databases.',
            warn: false,
        },
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-1.5">
                        <DialogTitle>Add a volume</DialogTitle>
                        <DialogDescription>
                            For files that need to survive deploys, such as
                            uploads, SQLite databases or caches you can’t
                            rebuild.
                        </DialogDescription>
                    </div>
                    <div className="flex flex-col gap-2">
                        <label
                            htmlFor="volume-mount-path"
                            className="type-label"
                        >
                            Where your app writes
                        </label>
                        <Input
                            id="volume-mount-path"
                            autoFocus
                            value={form.data.mountPath}
                            onChange={(event) =>
                                form.setData('mountPath', event.target.value)
                            }
                            placeholder="/app/data"
                            autoComplete="off"
                            spellCheck={false}
                            className="h-11 font-mono text-[15px]"
                            aria-invalid={
                                path !== '' && !valid ? true : undefined
                            }
                        />
                        <InputError message={form.errors.mountPath} />
                        {path !== '' && !valid && !form.errors.mountPath && (
                            <p className="type-small text-status-progress">
                                An absolute path inside the container, like
                                /app/data.
                            </p>
                        )}
                        {picks.length > 0 && (
                            <div className="flex flex-wrap gap-1.5 pt-1">
                                {picks.map((pick) => (
                                    <button
                                        key={pick.path}
                                        type="button"
                                        onClick={() =>
                                            form.setData('mountPath', pick.path)
                                        }
                                        className={cn(
                                            'inline-flex h-8 items-center gap-2 rounded-lg border px-2.5 type-small transition-colors duration-fast hover:border-border-strong hover:bg-hover',
                                            path === pick.path &&
                                                'border-foreground bg-hover',
                                        )}
                                    >
                                        <code className="type-mono-small">
                                            {pick.path}
                                        </code>
                                        <span className="text-muted-foreground">
                                            {pick.label}
                                        </span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    <StoragePicker
                        kind={context.node.kind}
                        value={form.data.storage}
                        onChange={(storage) => form.setData('storage', storage)}
                        error={form.errors.storage}
                        server={
                            context.settings.volumes.find(
                                (volume) => volume.server !== null,
                            )?.server ?? null
                        }
                    />
                    <ol className="flex flex-col gap-3 rounded-xl bg-recessed p-4">
                        {consequences.map((item, index) => (
                            <li key={item.title} className="flex gap-3">
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'flex size-5 shrink-0 items-center justify-center rounded-full border type-small tabular-nums',
                                        item.warn
                                            ? 'border-status-progress text-status-progress'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {index + 1}
                                </span>
                                <span className="flex flex-col gap-0.5">
                                    <span className="type-body font-medium">
                                        {item.title}
                                    </span>
                                    <span
                                        className={cn(
                                            'type-small',
                                            item.warn
                                                ? 'text-status-progress'
                                                : 'text-muted-foreground',
                                        )}
                                    >
                                        {item.detail}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ol>
                    <DialogSave
                        route={context.route}
                        name={context.node.name}
                        stages="restart"
                        verb="Add"
                        disabled={!valid}
                        busy={form.processing}
                        onCancel={() => onOpenChange(false)}
                        onSave={save}
                    />
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Volumes (docs/07 `volumes`, docs/14 §2): data that survives deploys, as
 * cards. App and image services add them through a guided dialog
 * (staged; created on the next deploy, then the service stays on that
 * server and its volumes are backed up as snapshots).
 */
export function VolumesSection({ context }: { context: SettingsContext }) {
    const { node, settings } = context;
    const { active } = useSettingsPage();
    const [adding, setAdding] = useState(false);
    const [changing, setChanging] = useState<Volume | null>(null);
    const [removing, setRemoving] = useState<Volume | null>(null);
    const canAdd = context.canUpdate && node.capabilities.ownsVolumes;
    const [access, setAccess] = useState<Volume | null>(null);
    const [moving, setMoving] = useState(false);
    const [movingServer, setMovingServer] = useState(false);
    const move = settings.storageMove;
    const moveRuns =
        move !== null &&
        !['succeeded', 'cancelled', 'failed', 'rolled_back'].includes(
            move.status,
        );
    const changesServer =
        settings.handover !== null && settings.handover.phase !== 'ended';
    const placed = settings.volumes.some(
        (volume) => volume.server !== null && !volume.removing,
    );

    useLiveProps(['panel'], {
        while: moveRuns || changesServer,
        everyMs: 3000,
    });

    return (
        <SettingsPage
            title="Volumes"
            description={
                node.kind === 'database'
                    ? 'Where the database keeps its data, managed by launchroom.'
                    : settings.volumes.some((volume) => volume.severalServers)
                      ? 'Storage that keeps files across deploys.'
                      : 'Storage that keeps files across deploys. A service with a volume runs as one replica on the server that holds it.'
            }
            actions={
                canAdd &&
                settings.volumes.length > 0 && (
                    <Button
                        variant="outline"
                        data-setting="add-volume"
                        onClick={() => setAdding(true)}
                    >
                        <Plus /> Add volume
                    </Button>
                )
            }
        >
            <TakeoverNotes
                takeovers={settings.takeovers}
                canManage={settings.movableInstanceId !== null}
            />
            {settings.handover && (
                <HandoverPanel
                    move={settings.handover}
                    canManage={
                        settings.movableInstanceId !== null &&
                        settings.handover.scope === 'service'
                    }
                />
            )}
            {move && (
                <StorageMovePanel
                    move={move}
                    canDeleteCopies={settings.movableInstanceId !== null}
                />
            )}
            {settings.volumes.length === 0 ? (
                <EmptyState
                    icon={HardDrive}
                    title="No volumes"
                    action={
                        canAdd && (
                            <Button
                                data-setting="add-volume"
                                onClick={() => setAdding(true)}
                            >
                                <Plus /> Add volume
                            </Button>
                        )
                    }
                >
                    Files outside a volume are reset with each deploy. Add a
                    volume for files that need to stay.
                </EmptyState>
            ) : (
                <ul data-setting="volumes-list" className="flex flex-col gap-4">
                    {settings.volumes.map((volume) => (
                        <VolumeCard
                            key={volume.id}
                            volume={volume}
                            context={context}
                            canChange={canAdd}
                            onChange={() => setChanging(volume)}
                            onRemove={() => setRemoving(volume)}
                            onAccess={() => setAccess(volume)}
                        />
                    ))}
                </ul>
            )}
            {settings.movableInstanceId &&
                settings.volumes.some((volume) => !volume.severalServers) &&
                placed &&
                !moveRuns &&
                !changesServer && (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-xl border bg-card px-5 py-4 shadow-card">
                            <span className="flex min-w-0 flex-col gap-0.5">
                                <span className="type-body font-medium">
                                    More room or a faster disk
                                </span>
                                <span className="type-small text-muted-foreground">
                                    Its data can move to another disk or network
                                    storage of this server.
                                </span>
                            </span>
                            <Button
                                variant="outline"
                                data-setting="move-storage"
                                onClick={() => setMoving(true)}
                            >
                                Move to another storage
                            </Button>
                            <MoveStorageDialog
                                instanceId={settings.movableInstanceId}
                                service={node.name}
                                open={moving}
                                onOpenChange={setMoving}
                            />
                        </div>
                        {settings.canMoveServer && (
                            <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-xl border bg-card px-5 py-4 shadow-card">
                                <span className="flex min-w-0 flex-col gap-0.5">
                                    <span className="type-body font-medium">
                                        Run it on another server
                                    </span>
                                    <span className="type-small text-muted-foreground">
                                        Another server uses the same storage, so
                                        nothing is copied.
                                    </span>
                                </span>
                                <Button
                                    variant="outline"
                                    data-setting="move-server"
                                    onClick={() => setMovingServer(true)}
                                >
                                    Move to another server
                                </Button>
                                <ServerMoveDialog
                                    moving={{
                                        kind: 'service',
                                        id: settings.movableInstanceId,
                                        name: node.name,
                                    }}
                                    open={movingServer}
                                    onOpenChange={setMovingServer}
                                />
                            </div>
                        )}
                        {/* Below every button, because it arrives after the page. */}
                        {active && (
                            <ServiceStorageSuggestion
                                instanceId={settings.movableInstanceId}
                            />
                        )}
                    </>
                )}
            {active && placed && (
                <ServiceDiskGrowth instanceId={node.instanceId} />
            )}
            {canAdd && (
                <>
                    <AddVolumeDialog
                        context={context}
                        open={adding}
                        onOpenChange={setAdding}
                    />
                    <ChangeVolumeDialog
                        key={`change-${changing?.id ?? ''}`}
                        context={context}
                        volume={changing}
                        onOpenChange={(open) => !open && setChanging(null)}
                    />
                    {access && settings.volumes[0] && (
                        <VolumeAccessDialog
                            instanceId={node.instanceId}
                            service={node.name}
                            volume={access}
                            unprotected={
                                !access.backupEnabled ||
                                !node.backup ||
                                node.backup.status === 'unconfigured'
                            }
                            onClose={() => setAccess(null)}
                        />
                    )}
                    <RemoveVolumeDialog
                        key={`remove-${removing?.id ?? ''}`}
                        context={context}
                        volume={removing}
                        onOpenChange={(open) => !open && setRemoving(null)}
                    />
                </>
            )}
            {node.kind === 'database' && settings.volumes.length > 0 && (
                <p className="type-small text-muted-foreground">
                    launchroom manages this volume, so its path can’t change and
                    it can’t be removed here. Removing the database keeps its
                    volume on the server.
                </p>
            )}
        </SettingsPage>
    );
}
