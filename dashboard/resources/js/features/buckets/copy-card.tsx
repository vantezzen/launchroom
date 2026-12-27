import { router, useForm } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Callout } from '@/components/patterns/callout';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { OptionCards } from '@/components/patterns/option-cards';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { formatBytes, plural } from '@/lib/format';
import copyRoutes from '@/routes/projects/services/copy';

type Settings = App.Data.Buckets.BucketCopySettingsData;
type CopyStatus = App.Data.Buckets.BucketCopyStatusData;
type Server = App.Data.Buckets.BucketCopyServerData;

/** Under this, the copy counts as in sync (one pass a minute plus the pass itself). */
const IN_SYNC_SECONDS = 120;

function CopyTile() {
    return (
        <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-md border bg-card text-foreground">
            <Copy aria-hidden="true" className="size-4" />
        </span>
    );
}

function secondsSince(iso: string, now: number): number {
    return Math.max(0, Math.round((now - new Date(iso).getTime()) / 1000));
}

/** "2 minutes", "3 hours": how far behind, in words. */
function span(seconds: number): string {
    if (seconds >= 5400) {
        const hours = Math.round(seconds / 3600);

        return plural(hours, 'hour');
    }

    const minutes = Math.max(1, Math.round(seconds / 60));

    return plural(minutes, 'minute');
}

function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function files(count: number): string {
    return plural(count, 'file');
}

/** The copy's state in one line, with a word and an icon (never colour alone). */
export function copyStatus(
    copy: CopyStatus,
    now: number = Date.now(),
): {
    label: string;
    description: string;
    state: StatusState;
    word: string;
} {
    if (copy.status === 'rejoining') {
        const old = copy.failedOverFrom ?? copy.server;

        return copy.serverOnline
            ? {
                  label: `${old} is becoming the copy`,
                  description:
                      'Files written there just before it went offline are copied over first, then it stays in sync.',
                  state: 'progress',
                  word: 'Rejoining',
              }
            : {
                  label: `${old} becomes the copy when it’s back online`,
                  description:
                      'Files written there just before it went offline are copied over first.',
                  state: 'idle',
                  word: 'Waiting',
              };
    }

    if (copy.status === 'copying') {
        return {
            label: `Copying the files to ${copy.server}`,
            description:
                copy.objectsBehind > 0
                    ? `${files(copy.objectsBehind)} left (${formatBytes(copy.bytesBehind)}).`
                    : 'Listing the files on both servers.',
            state: copy.error ? 'failed' : 'progress',
            word: copy.error ? 'Stopped' : 'Copying',
        };
    }

    const behind =
        copy.lastSyncedAt === null
            ? null
            : secondsSince(copy.lastSyncedAt, now);
    const inSync = behind !== null && behind < IN_SYNC_SECONDS;
    const label = `Copy on ${copy.server}: ${inSync || behind === null ? 'in sync' : `${span(behind)} behind`}`;

    if (copy.error) {
        return {
            label,
            description: `The last sync failed${copy.errorSince ? ` (since ${clock(copy.errorSince)})` : ''}: ${copy.error}`,
            state: 'failed',
            word: 'Sync failing',
        };
    }

    return {
        label,
        description: `${files(copy.objects)} (${formatBytes(copy.bytes)}). Last synced ${copy.lastSyncedAt ? clock(copy.lastSyncedAt) : 'not yet'}.`,
        state: inSync && copy.guardSince === null ? 'active' : 'warning',
        word:
            copy.guardSince !== null
                ? 'Deletions held'
                : inSync
                  ? 'In sync'
                  : 'Behind',
    };
}

/** "Files written after 14:02 may be missing: that's 3 minutes before server-1 went offline." */
export function missingLine(
    copy: CopyStatus,
    primary: string,
    lastSeenAt: string | null,
): string {
    if (copy.lastSyncedAt === null) {
        return 'The copy never completed a sync.';
    }

    const before =
        lastSeenAt === null
            ? null
            : Math.max(
                  0,
                  Math.round(
                      (new Date(lastSeenAt).getTime() -
                          new Date(copy.lastSyncedAt).getTime()) /
                          1000,
                  ),
              );

    return `Files written after ${clock(copy.lastSyncedAt)} may be missing${before === null ? '.' : `: that’s ${span(before)} before ${primary} went offline.`}`;
}

function diskLine(server: Server): string | null {
    if (server.needMb === null) {
        return server.freeMb === null
            ? null
            : `${formatBytes(server.freeMb * 1024 * 1024)} free. The bucket’s size isn’t known yet.`;
    }

    const need = formatBytes(server.needMb * 1024 * 1024);

    return server.freeMb === null
        ? `Needs about ${need}.`
        : `Needs about ${need} on ${server.name}, ${formatBytes(server.freeMb * 1024 * 1024)} free.`;
}

/**
 * "Copy on another server" on a Bucket service's Source settings (D160): a
 * standby copy the bucket's server keeps in sync every minute. Its sync
 * state, the delete guard, the switch while the bucket's server is
 * offline, and setting it up or removing it.
 */
export function CopyCard({
    settings,
    route,
    now = Date.now(),
}: {
    settings: Settings;
    route: [string, string, string];
    /** Fixed time for the design gallery. */
    now?: number;
}) {
    const [choosing, setChoosing] = useState(false);
    const copy = settings.copy;
    const primary = settings.primary ?? 'this server';
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true, preserveState: true });
    const eligible = settings.servers.filter((server) => server.eligible);

    const row = (() => {
        if (copy === null) {
            const reason =
                settings.unavailable ??
                (settings.servers.length === 0
                    ? 'Add a second server to keep a copy there.'
                    : eligible.length === 0
                      ? settings.servers
                            .map((server) => server.reason)
                            .filter((line) => line !== null)
                            .join(' ')
                      : null);

            return (
                <SettingsRow
                    media={<CopyTile />}
                    label="No copy"
                    description={
                        reason ??
                        `If ${primary} goes offline, the files are unavailable until it’s back.`
                    }
                >
                    {settings.canManage && reason === null && (
                        <Button
                            variant="outline"
                            onClick={() => setChoosing(true)}
                        >
                            Keep a copy on another server
                        </Button>
                    )}
                </SettingsRow>
            );
        }

        const line = copyStatus(copy, now);

        return (
            <SettingsRow
                media={<CopyTile />}
                align="start"
                label={line.label}
                description={
                    <span className="break-words">{line.description}</span>
                }
            >
                <Status state={line.state} label={line.word} />
                {settings.canManage && (
                    <ConfirmPopover
                        title="Stop keeping a copy?"
                        tone="destructive"
                        consequence={`${copy.server} stops running the copy. Its files stay on that server’s disk; keeping a copy there again continues from them.`}
                        confirmLabel="Stop keeping a copy"
                        onConfirm={() =>
                            router.delete(copyRoutes.destroy(route).url, {
                                preserveScroll: true,
                                preserveState: true,
                            })
                        }
                    >
                        <Button variant="ghost">Stop keeping a copy</Button>
                    </ConfirmPopover>
                )}
            </SettingsRow>
        );
    })();

    const guard = copy !== null && copy.guardSince !== null && (
        <div className="px-5 py-4">
            <Callout
                tone="warning"
                title={`${files(copy.pendingDeletes)} on the copy were deleted here`}
                actions={
                    settings.canManage &&
                    copy.approvedDeletes === null && (
                        <ConfirmPopover
                            title="Delete them on the copy too?"
                            tone="destructive"
                            align="start"
                            consequence={`The next sync deletes ${files(copy.pendingDeletes)} on ${copy.server}. Backups of the bucket keep them for their retention.`}
                            confirmLabel="Delete on the copy"
                            onConfirm={() =>
                                post(copyRoutes.deletes(route).url)
                            }
                        >
                            <Button variant="outline">
                                Delete them on the copy too
                            </Button>
                        </ConfirmPopover>
                    )
                }
            >
                {copy.approvedDeletes !== null
                    ? 'They are deleted on the copy with the next sync.'
                    : 'launchroom stopped mirroring deletions because that’s more than a tenth of the files. If they were deleted by mistake, restore them from a backup.'}
            </Callout>
        </div>
    );

    const failover = copy !== null &&
        copy.status !== 'rejoining' &&
        !settings.primaryOnline &&
        settings.primary !== null && (
            <div className="px-5 py-4">
                <Callout
                    tone="error"
                    title={`${primary} is offline`}
                    actions={
                        settings.canManage &&
                        copy.status === 'active' &&
                        copy.serverOnline && (
                            <ConfirmPopover
                                title={`Use the copy on ${copy.server}?`}
                                align="start"
                                body={
                                    <span className="flex flex-col gap-1.5 type-body">
                                        <span>
                                            {missingLine(
                                                copy,
                                                primary,
                                                settings.primaryLastSeenAt,
                                            )}
                                        </span>
                                        {copy.objectsBehind > 0 && (
                                            <span>
                                                {`${files(copy.objectsBehind)} (${formatBytes(copy.bytesBehind)}) were still waiting to be copied.`}
                                            </span>
                                        )}
                                    </span>
                                }
                                consequence={`Apps reach the bucket on ${copy.server} right away. When ${primary} is back, it becomes the copy.`}
                                confirmLabel="Use the copy"
                                onConfirm={() =>
                                    post(copyRoutes.use(route).url)
                                }
                            >
                                <Button>Use the copy</Button>
                            </ConfirmPopover>
                        )
                    }
                >
                    {copy.status === 'copying'
                        ? 'The copy isn’t complete yet, so it can’t take over.'
                        : !copy.serverOnline
                          ? `${copy.server} is offline too.`
                          : `Apps can’t reach the bucket’s files until ${primary} is back, or until you switch to the copy on ${copy.server}.`}
                </Callout>
            </div>
        );

    return (
        <SettingsCard
            setting="copy"
            title="Copy on another server"
            description="A standby copy that can take over while the bucket’s server is offline."
            footer="launchroom copies new and changed files every minute. Backups still come from the bucket’s own server."
        >
            {failover}
            {row}
            {guard}
            <KeepCopySheet
                open={choosing}
                onOpenChange={setChoosing}
                settings={settings}
                route={route}
            />
        </SettingsCard>
    );
}

/**
 * Pick the server for a Bucket service's copy (D160): eligible servers with
 * the disk it needs, the others disabled with the reason.
 */
export function KeepCopySheet({
    open,
    onOpenChange,
    settings,
    route,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    settings: Settings;
    route: [string, string, string];
}) {
    const first = settings.servers.find((server) => server.eligible);
    const form = useForm<{ server: string }>({ server: first?.id ?? '' });

    useEffect(() => {
        if (open) {
            form.setData({ server: first?.id ?? '' });
            form.clearErrors();
        }
        // Reset only when the sheet opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(copyRoutes.store(route).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            media={<CopyTile />}
            title="Keep a copy on another server"
            description={`Of the files on ${settings.primary ?? 'this server'}.`}
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="keep-copy-form"
                        disabled={form.processing || form.data.server === ''}
                    >
                        Keep a copy
                    </Button>
                </div>
            }
        >
            <form
                id="keep-copy-form"
                onSubmit={submit}
                className="flex flex-col gap-6"
            >
                <SheetSection title="Server">
                    <OptionCards
                        label="Server for the copy"
                        value={
                            form.data.server === '' ? null : form.data.server
                        }
                        onChange={(server) => form.setData('server', server)}
                        className="sm:grid-cols-1"
                        options={settings.servers.map((server) => ({
                            value: server.id,
                            title: server.name,
                            description: server.eligible
                                ? (diskLine(server) ??
                                  'Runs a second copy of the bucket, reachable only from the bucket’s server.')
                                : (server.reason ?? 'Can’t keep the copy.'),
                            disabled: !server.eligible,
                        }))}
                    />
                    <InputError message={form.errors.server} />
                </SheetSection>
                <SheetSection title="How it works">
                    <p className="type-body text-muted-foreground">
                        launchroom copies new and changed files every minute. If{' '}
                        {settings.primary ?? 'this server'} goes offline you can
                        switch to the copy; files written in the last minute or
                        so may be missing.
                    </p>
                    <p className="type-small text-muted-foreground">
                        Deletions are mirrored too, unless more than a tenth of
                        the files go at once: then the copy keeps them until you
                        confirm.
                    </p>
                </SheetSection>
            </form>
        </SidePanel>
    );
}
