import { router } from '@inertiajs/react';
import { HardDrive, KeyRound, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { StatusPill } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Switch } from '@/components/ui/switch';
import { formatBytes } from '@/lib/format';
import storage from '@/routes/projects/services/storage';
import {
    ExternalStorageSheet,
    StorageKeysSheet,
} from './external-storage-sheet';

type Settings = App.Data.Buckets.BucketStorageSettingsData;
type Backing = App.Data.Buckets.BucketBackingData;

function ServerTile() {
    return (
        <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-md border bg-card text-foreground">
            <HardDrive aria-hidden="true" className="size-4" />
        </span>
    );
}

/** "Production: Cloudflare R2. Staging: on this server." */
function othersLine(others: App.Data.Buckets.EnvironmentStorageData[]): string {
    return others
        .map(
            (other) =>
                `${other.name}: ${other.storage.provider === null ? 'on this server' : other.storage.label}`,
        )
        .join('. ')
        .concat(others.length > 0 ? '.' : '');
}

function copyDetail(backing: Backing): string | undefined {
    if (backing.progress) {
        return backing.progress;
    }

    if (backing.copiesTotal !== null && backing.copiesTotal > 1) {
        return `${backing.copiesDone ?? 0} of ${backing.copiesTotal} buckets`;
    }

    return undefined;
}

/**
 * "Where the files live" on a Bucket service's Source settings (D150): on
 * this server (versitygw, backed up with its volume) or at a provider (the
 * provider keeps them). One row for this environment, the copy while files
 * move, the previews choice, and the other environments in one line.
 */
export function StorageCard({
    settings,
    route,
}: {
    settings: Settings;
    route: [string, string, string];
}) {
    const [choosing, setChoosing] = useState(false);
    const [rekeying, setRekeying] = useState(false);
    const [copyBack, setCopyBack] = useState(true);
    const backing = settings.backing;
    const lasting = settings.environmentKind !== 'preview';
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true, preserveState: true });

    const stop = (
        <ConfirmPopover
            title="Stop the move?"
            consequence={
                backing?.status === 'returning' ||
                backing?.status === 'return_failed'
                    ? 'The files stay at the provider and apps keep using it. Nothing is deleted.'
                    : 'Apps keep the bucket on this server. Files copied so far stay at the provider.'
            }
            confirmLabel="Stop"
            onConfirm={() => post(storage.cancel(route).url)}
        >
            <Button variant="ghost">Stop</Button>
        </ConfirmPopover>
    );

    const row = (() => {
        if (backing === null) {
            return (
                <SettingsRow
                    media={<ServerTile />}
                    label="On this server"
                    description={
                        settings.domain
                            ? `Served at ${settings.domain}. Remove the domain to keep the files at a provider.`
                            : 'Files live on the service’s volume, so volume backups cover them.'
                    }
                >
                    {settings.canManage && (
                        <Button
                            variant="outline"
                            disabled={settings.domain !== null}
                            onClick={() => setChoosing(true)}
                        >
                            Use a provider
                        </Button>
                    )}
                </SettingsRow>
            );
        }

        const media = <Logo kind={backing.logo} size={32} />;

        switch (backing.status) {
            case 'copying':
                return (
                    <SettingsRow
                        media={media}
                        label={`Copying files to ${backing.label}`}
                        description="Apps keep the bucket on this server until the copy is done."
                    >
                        <StatusPill
                            state="progress"
                            label="Copying"
                            detail={copyDetail(backing)}
                        />
                        {settings.canManage && stop}
                    </SettingsRow>
                );
            case 'returning':
                return (
                    <SettingsRow
                        media={<ServerTile />}
                        label="Moving the files back to this server"
                        description={
                            backing.copiesTotal === null
                                ? 'Deploy to start the bucket on this server. The files are copied back once it runs, then apps switch.'
                                : `Apps keep ${backing.label} until the copy is done.`
                        }
                    >
                        <StatusPill
                            state={
                                backing.copiesTotal === null
                                    ? 'staged'
                                    : 'progress'
                            }
                            label={
                                backing.copiesTotal === null
                                    ? 'Waits for a deploy'
                                    : 'Copying'
                            }
                            detail={copyDetail(backing)}
                        />
                        {settings.canManage && stop}
                    </SettingsRow>
                );
            case 'copy_failed':
            case 'return_failed':
                return (
                    <SettingsRow
                        media={media}
                        align="start"
                        label={
                            backing.status === 'copy_failed'
                                ? `The copy to ${backing.label} stopped`
                                : 'The copy back stopped'
                        }
                        description={
                            <span className="break-words">
                                {backing.error ?? 'The copy failed.'} A retry
                                skips the files already there.
                            </span>
                        }
                    >
                        <StatusPill state="failed" label="Stopped" />
                        {settings.canManage && (
                            <>
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        post(storage.retry(route).url)
                                    }
                                >
                                    <RotateCcw aria-hidden="true" />
                                    Retry
                                </Button>
                                {stop}
                            </>
                        )}
                    </SettingsRow>
                );
            default:
                return (
                    <SettingsRow
                        media={media}
                        align="start"
                        label={backing.label}
                        description={
                            <span className="flex flex-col gap-0.5">
                                <span className="truncate type-mono-small">
                                    {backing.endpoint}
                                    {backing.buckets
                                        .filter(
                                            (bucket) =>
                                                bucket.remote !== bucket.name,
                                        )
                                        .map(
                                            (bucket) =>
                                                ` ${bucket.name} → ${bucket.remote}`,
                                        )
                                        .join(',')}
                                </span>
                                <span>
                                    {backing.provider === 'other'
                                        ? 'The provider'
                                        : backing.label}{' '}
                                    keeps these files. launchroom doesn’t back
                                    them up.
                                    {backing.copied &&
                                        backing.copied.objects > 0 &&
                                        ` ${backing.copied.objects.toLocaleString()} files (${formatBytes(backing.copied.bytes)}) came from this server.`}
                                </span>
                            </span>
                        }
                    >
                        {settings.canManage && (
                            <>
                                <Button
                                    variant="ghost"
                                    onClick={() => setRekeying(true)}
                                >
                                    <KeyRound aria-hidden="true" />
                                    Keys
                                    {backing.accessKeyHint && (
                                        <span className="type-mono-small text-muted-foreground">
                                            …{backing.accessKeyHint}
                                        </span>
                                    )}
                                </Button>
                                <ConfirmPopover
                                    title="Move the files to this server?"
                                    body={
                                        <label className="flex items-start gap-2.5">
                                            <Checkbox
                                                checked={copyBack}
                                                onCheckedChange={(checked) =>
                                                    setCopyBack(
                                                        checked === true,
                                                    )
                                                }
                                                className="mt-0.5"
                                            />
                                            <span className="type-body">
                                                Copy the files back from{' '}
                                                {backing.label} first
                                            </span>
                                        </label>
                                    }
                                    consequence={
                                        copyBack
                                            ? 'The bucket on this server starts with the next deploy, the files come back, then apps switch. Nothing at the provider is deleted.'
                                            : 'Apps switch to the bucket on this server with the next deploy, with what its volume still holds. Nothing at the provider is deleted.'
                                    }
                                    confirmLabel="Move here"
                                    onConfirm={() =>
                                        router.delete(
                                            storage.destroy(route).url,
                                            {
                                                data: { copyFiles: copyBack },
                                                preserveScroll: true,
                                                preserveState: true,
                                            },
                                        )
                                    }
                                >
                                    <Button variant="outline">
                                        Move to this server
                                    </Button>
                                </ConfirmPopover>
                            </>
                        )}
                    </SettingsRow>
                );
        }
    })();

    return (
        <SettingsCard
            setting="storage"
            title="Where the files live"
            description={`In ${settings.environmentName}.`}
            footer={
                settings.others.length > 0
                    ? othersLine(settings.others)
                    : undefined
            }
        >
            {row}
            {backing?.status === 'active' && lasting && (
                <SettingsRow
                    label="Previews use the provider too"
                    htmlFor="storage-previews"
                    inline
                    description={
                        settings.previewsLocked
                            ? 'Off while production secrets must differ from preview.'
                            : backing.previewsInherit
                              ? 'New previews read and write the real buckets.'
                              : 'New previews get their own empty bucket on your server.'
                    }
                >
                    <Switch
                        id="storage-previews"
                        checked={backing.previewsInherit}
                        disabled={
                            !settings.canManage || settings.previewsLocked
                        }
                        onCheckedChange={(checked) =>
                            router.patch(
                                storage.update(route).url,
                                { previewsInherit: checked },
                                { preserveScroll: true, preserveState: true },
                            )
                        }
                    />
                </SettingsRow>
            )}
            <ExternalStorageSheet
                open={choosing}
                onOpenChange={setChoosing}
                settings={settings}
                route={route}
            />
            {backing && (
                <StorageKeysSheet
                    open={rekeying}
                    onOpenChange={setRekeying}
                    label={backing.label}
                    route={route}
                />
            )}
        </SettingsCard>
    );
}
