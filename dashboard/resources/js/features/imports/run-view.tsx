import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    Database,
    FolderOpen,
    Globe,
    HardDrive,
    Layers,
    Package,
    RotateCcw,
    Upload,
} from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { ProjectIcon } from '@/components/project-icon';
import { StepIcon } from '@/components/steps/step-icon';
import { Status, StatusPill } from '@/components/status';
import { TransferBar } from '@/components/transfer-bar';
import type { TransferState } from '@/components/transfer-bar';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import { uploadFile } from '@/features/data-transfer/upload';
import { clockTime } from './discovery-progress';
import {
    failedHeadline,
    itemStatus,
    stepLabel,
    visibleSteps,
} from './item-status';
import { SourceLogo } from './source-picker';

type Item = App.Data.Imports.Pages.ImportRunItemData;
type RunProject = App.Data.Imports.Pages.ImportRunProjectData;

export type ItemActions = {
    onRetry: (item: Item) => void;
    /** `confirmed` is true once the reader accepted the skip warning. */
    onSkip: (item: Item, confirmed: boolean) => void;
    /** Where a dump for a database item is announced (`imports.items.upload`). */
    uploadUrl?: (item: Item) => string;
    onUploaded?: () => void;
    busy?: string | null;
};

/** The launchroom mark on a logo tile, beside a source's tile. */
export function LaunchroomTile({ size = 32 }: { size?: 32 | 44 }) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex shrink-0 items-center justify-center border bg-card text-foreground',
                size === 44 ? 'size-11 rounded-[11px]' : 'size-8 rounded-[9px]',
            )}
        >
            <AppLogoIcon className={size === 44 ? 'size-7' : 'size-5'} />
        </span>
    );
}

/** Source logo, an arrow and the launchroom mark: "it moves from there to here". */
export function MoveMark({
    source,
}: {
    source: App.Enums.Imports.ImportSourceKind;
}) {
    return (
        <span aria-hidden="true" className="flex shrink-0 items-center gap-1.5">
            <SourceLogo kind={source} size={44} />
            <ArrowRight className="size-4 text-faint" />
            <LaunchroomTile size={44} />
        </span>
    );
}

/**
 * The run's hero (docs/notes 04 §5): where it moves, the count that
 * matters ("3 of 5 projects ready"), the sentence that frees the reader
 * ("You can close this page."), and one bar for the whole run.
 */
export function RunHero({
    run,
    progress,
    actions,
}: {
    run: App.Data.Imports.Pages.ImportRunHeaderData;
    progress: App.Data.Imports.Pages.ImportRunProgressData;
    actions?: ReactNode;
}) {
    const waiting = run.status === 'needs_you';
    // The bar follows the data while there is data to copy (the slow
    // part), else the projects.
    const percent =
        progress.bytesExpected > 0
            ? Math.min(
                  100,
                  (progress.bytesCopied / progress.bytesExpected) * 100,
              )
            : progress.projectsTotal === 0
              ? 0
              : (progress.projectsReady / progress.projectsTotal) * 100;

    return (
        <section
            aria-label="Import progress"
            className="overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="flex flex-col gap-5 p-5 sm:flex-row sm:items-start sm:justify-between sm:p-6">
                <div className="flex min-w-0 flex-col items-start gap-4 sm:flex-row">
                    <MoveMark source={run.sourceKind} />
                    <div className="flex min-w-0 flex-col gap-1">
                        <h2 className="type-stat" aria-live="polite">
                            {progress.projectsReady} of {progress.projectsTotal}{' '}
                            {progress.projectsTotal === 1
                                ? 'project'
                                : 'projects'}{' '}
                            ready
                        </h2>
                        <p className="max-w-[60ch] type-body text-muted-foreground">
                            {waiting
                                ? 'Some items need input. The rest of the import continues.'
                                : "You can close this page. The import keeps going and you get a notification when it's done."}
                        </p>
                    </div>
                </div>
                {actions && (
                    <div className="flex shrink-0 flex-wrap items-center gap-2 sm:pt-1">
                        {actions}
                    </div>
                )}
            </div>
            <div className="flex flex-col gap-2 border-t bg-recessed px-5 py-3.5 sm:px-6">
                <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 type-small text-muted-foreground">
                    <span>
                        From {run.sourceLabel}
                        {run.account &&
                            !run.sourceLabel.includes(run.account) && (
                                <> account {run.account}</>
                            )}
                    </span>
                    {progress.bytesExpected > 0 && (
                        <span className="tabular-nums">
                            <span className="text-foreground">
                                {formatBytes(progress.bytesCopied)}
                            </span>{' '}
                            of {formatBytes(progress.bytesExpected)} copied
                        </span>
                    )}
                </div>
                <Progress
                    value={percent}
                    aria-label={`${progress.projectsReady} of ${progress.projectsTotal} projects ready`}
                />
            </div>
        </section>
    );
}

/** "Picked up where it stopped at 14:02." after launchroom restarted mid-run. */
export function ResumeRow({ at }: { at: string }) {
    return (
        <p className="flex items-center gap-2 type-small text-muted-foreground">
            <RotateCcw aria-hidden="true" className="size-3.5" />
            Picked up where it stopped at {clockTime(at)}.
        </p>
    );
}

/**
 * One launchroom project while it's imported: its name and status, the
 * project's own steps as a compact track, then one row per database (a
 * transfer bar), environment, volume and domain. A failed row opens with
 * the cause and Retry / Skip; the others keep going.
 */
export function ProjectRunCard({
    project,
    actions,
    cutoverHref,
}: {
    project: RunProject;
    actions: ItemActions;
    /** Where domains are switched, once there are any. */
    cutoverHref?: string;
}) {
    const item = project.project;
    const status = itemStatus(item);

    return (
        <article className="overflow-hidden rounded-xl border bg-card shadow-card">
            <header className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3.5 sm:px-5">
                <ProjectIcon name={project.name} size={32} />
                <h3 className="min-w-0 flex-1 truncate type-heading">
                    {project.name}
                </h3>
                <StatusPill state={status.state} label={status.label} />
                {project.href && (
                    <Button asChild variant="ghost" size="sm">
                        <Link href={project.href}>
                            <FolderOpen aria-hidden="true" />
                            Open project
                        </Link>
                    </Button>
                )}
            </header>

            <div className="border-t px-4 py-3 sm:px-5">
                <StepTrack item={item} />
                {item.status === 'failed' && (
                    <FailedNote
                        item={item}
                        actions={actions}
                        className="mt-3"
                    />
                )}
            </div>

            {project.databases.length > 0 && (
                <Group>
                    {project.databases.map((database) => (
                        <DatabaseRow
                            key={database.id}
                            item={database}
                            actions={actions}
                        />
                    ))}
                </Group>
            )}

            {[...project.environments, ...project.volumes].length > 0 && (
                <Group>
                    {project.environments.map((entry) => (
                        <SimpleRow
                            key={entry.id}
                            item={entry}
                            icon={<Layers className="size-4" />}
                            actions={actions}
                        />
                    ))}
                    {project.volumes.map((entry) => (
                        <SimpleRow
                            key={entry.id}
                            item={entry}
                            icon={<HardDrive className="size-4" />}
                            mono
                            actions={actions}
                        />
                    ))}
                </Group>
            )}

            {project.buckets.length > 0 && (
                <Group>
                    {project.buckets.map((entry) => (
                        <SimpleRow
                            key={entry.id}
                            item={entry}
                            icon={<Package className="size-4" />}
                            mono
                            actions={actions}
                        />
                    ))}
                </Group>
            )}

            {project.domains.length > 0 && (
                <Group>
                    {project.domains.map((entry) => (
                        <SimpleRow
                            key={entry.id}
                            item={entry}
                            icon={<Globe className="size-4" />}
                            mono
                            actions={actions}
                            trailing={
                                entry.status !== 'done' &&
                                cutoverHref && (
                                    <Link
                                        href={cutoverHref}
                                        className="inline-flex items-center gap-1 type-label text-muted-foreground hover:text-foreground"
                                    >
                                        Switch
                                        <ArrowRight
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                    </Link>
                                )
                            }
                        />
                    ))}
                </Group>
            )}
        </article>
    );
}

function ItemTile({ children }: { children: ReactNode }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-8 shrink-0 items-center justify-center rounded-[9px] border bg-card text-muted-foreground"
        >
            {children}
        </span>
    );
}

function Group({ children }: { children: ReactNode }) {
    return <ul className="flex flex-col border-t">{children}</ul>;
}

/** The project's steps in one wrapping row: ✓ Create  ✓ Prepare  ◌ Deploy … */
function StepTrack({ item }: { item: Item }) {
    return (
        <ol
            aria-label={`Steps for ${item.label}`}
            className="flex flex-wrap gap-x-5 gap-y-2"
        >
            {visibleSteps(item).map(({ step, status }) => (
                <li
                    key={step}
                    className={cn(
                        'flex items-center gap-1.5 type-small',
                        status === 'pending' || status === 'skipped'
                            ? 'text-muted-foreground'
                            : 'text-foreground',
                    )}
                >
                    <StepIcon status={status} size={16} />
                    {stepLabel(step)}
                </li>
            ))}
        </ol>
    );
}

function transferState(item: Item): TransferState {
    switch (item.status) {
        case 'done':
            return 'done';
        case 'failed':
            return 'failed';
        case 'waiting':
            return 'waiting';
        case 'running':
            return item.step === 'copy' ? 'running' : 'pending';
        default:
            return 'pending';
    }
}

function DatabaseRow({ item, actions }: { item: Item; actions: ItemActions }) {
    const state = transferState(item);

    // Nothing was copied (it starts empty, as a cache or as chosen): a row, not a bar.
    if (
        item.status === 'done' &&
        item.expectedBytes === null &&
        !item.copiedBytes
    ) {
        return (
            <SimpleRow
                item={{ ...item, detail: item.message ?? item.detail }}
                icon={<Database className="size-4" />}
                actions={actions}
            />
        );
    }

    return (
        <li className="flex flex-col gap-3 border-b px-4 py-3.5 last:border-b-0 sm:px-5">
            <div className="flex items-start gap-3">
                <ItemTile>
                    <Database className="size-4" />
                </ItemTile>
                <TransferBar
                    className="min-w-0 flex-1"
                    label={
                        <span className="flex min-w-0 items-baseline gap-2">
                            <span className="truncate">{item.label}</span>
                            {item.detail && (
                                <span className="truncate type-mono-small font-normal text-muted-foreground">
                                    {item.detail}
                                </span>
                            )}
                        </span>
                    }
                    copied={item.copiedBytes ?? 0}
                    expected={item.expectedBytes}
                    state={state}
                    startedAt={item.startedAt}
                    detail={
                        item.status === 'waiting'
                            ? item.resumeAt
                                ? `Waits until ${clockTime(item.resumeAt)}`
                                : (item.message ??
                                  'Waits for your answer above')
                            : item.status === 'running' && item.step !== 'copy'
                              ? stepLabel(item.step)
                              : undefined
                    }
                />
            </div>
            {item.status === 'waiting' &&
                (item.canSkip || (item.canUpload && actions.uploadUrl)) && (
                    <div className="flex flex-wrap items-center gap-2 sm:ml-11">
                        {item.canUpload && actions.uploadUrl && (
                            <UploadDump
                                item={item}
                                url={actions.uploadUrl(item)}
                                onUploaded={actions.onUploaded}
                            />
                        )}
                        {item.canSkip && (
                            <SkipButton item={item} actions={actions} />
                        )}
                    </div>
                )}
            {item.status === 'failed' && (
                <FailedNote
                    item={item}
                    actions={actions}
                    className="sm:ml-11"
                />
            )}
        </li>
    );
}

/**
 * Upload a dump for one database: an ordinary resumable upload linked to
 * the item, which copies it into its own logical database.
 */
function UploadDump({
    item,
    url,
    onUploaded,
}: {
    item: Item;
    url: string;
    onUploaded?: () => void;
}) {
    const input = useRef<HTMLInputElement | null>(null);
    const [state, setState] = useState<
        | { kind: 'idle' }
        | { kind: 'uploading'; sent: number; total: number }
        | { kind: 'failed'; message: string }
    >({ kind: 'idle' });

    const start = (file: File) => {
        setState({ kind: 'uploading', sent: 0, total: file.size });
        void uploadFile({
            serviceInstanceId: item.id,
            createUrl: url,
            purpose: 'database_import',
            file,
            signal: new AbortController().signal,
            onProgress: (progress) =>
                setState({
                    kind: 'uploading',
                    sent: progress.sentBytes,
                    total: progress.totalBytes,
                }),
        })
            .then(() => {
                setState({ kind: 'idle' });
                onUploaded?.();
            })
            .catch((error: unknown) =>
                setState({
                    kind: 'failed',
                    message:
                        error instanceof Error
                            ? error.message
                            : 'The upload stopped. Try again.',
                }),
            );
    };

    return (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
            <input
                ref={input}
                type="file"
                className="sr-only"
                aria-label={`Dump file for ${item.label}`}
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = '';

                    if (file) {
                        start(file);
                    }
                }}
            />
            <Button
                size="sm"
                variant="outline"
                disabled={state.kind === 'uploading'}
                onClick={() => input.current?.click()}
            >
                <Upload aria-hidden="true" />
                {state.kind === 'uploading'
                    ? `Uploading ${formatBytes(state.sent)} of ${formatBytes(state.total)}`
                    : 'Upload a dump'}
            </Button>
            {state.kind === 'failed' && (
                <p role="alert" className="type-small text-status-error">
                    {state.message}
                </p>
            )}
        </div>
    );
}

/**
 * The line under a row's label: the reason while it waits, the step while
 * it runs and its own detail once done. A volume or bucket copy also says
 * how far it got ("1,204 of 3,890 files") and what it copied in the end.
 */
function rowLine(item: Item): string | null {
    const counted = item.kind === 'volume' || item.kind === 'bucket';

    if (item.status === 'waiting' && item.message) {
        return item.message;
    }

    if (item.status === 'running' || item.status === 'waiting') {
        return counted && item.message ? item.message : stepLabel(item.step);
    }

    return counted && item.status === 'done' && item.message
        ? item.message
        : item.detail;
}

function SimpleRow({
    item,
    icon,
    mono = false,
    actions,
    trailing,
}: {
    item: Item;
    icon: ReactNode;
    mono?: boolean;
    actions: ItemActions;
    trailing?: ReactNode;
}) {
    // A domain waiting for DNS isn't a problem: the old platform keeps
    // serving it until the reader switches on the cutover page.
    const status =
        item.kind === 'domain' &&
        item.step !== 'live' &&
        (item.status === 'waiting' || item.status === 'done')
            ? { state: 'idle' as const, label: 'Not switched yet' }
            : itemStatus(item);

    return (
        <li className="flex flex-col gap-3 border-b px-4 py-3 last:border-b-0 sm:px-5">
            <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
                <ItemTile>{icon}</ItemTile>
                <span className="flex min-w-0 flex-1 flex-col">
                    {item.href ? (
                        <Link
                            href={item.href}
                            className={cn(
                                'truncate type-label hover:underline',
                                mono && 'font-mono',
                            )}
                        >
                            {item.label}
                        </Link>
                    ) : (
                        <span
                            className={cn(
                                'truncate type-label',
                                mono && 'font-mono',
                            )}
                        >
                            {item.label}
                        </span>
                    )}
                    <span className="truncate type-small text-muted-foreground">
                        {rowLine(item)}
                    </span>
                </span>
                <span className="flex shrink-0 items-center gap-3 max-sm:w-full max-sm:justify-between max-sm:pl-11">
                    <Status state={status.state} label={status.label} />
                    {trailing}
                </span>
            </div>
            {item.status === 'failed' && (
                <FailedNote
                    item={item}
                    actions={actions}
                    className="sm:ml-11"
                />
            )}
        </li>
    );
}

/** The cause in one line and the item's one fix: Retry, or Skip it. */
function FailedNote({
    item,
    actions,
    className,
}: {
    item: Item;
    actions: ItemActions;
    className?: string;
}) {
    const busy = actions.busy === item.id;

    return (
        <div
            className={cn(
                'flex flex-col gap-3 rounded-lg bg-status-error-soft/50 px-3.5 py-3 sm:flex-row sm:items-center',
                className,
            )}
        >
            <p className="flex min-w-0 flex-1 items-start gap-2 type-small">
                <StepIcon status="failed" size={16} />
                <span className="[overflow-wrap:anywhere]">
                    <span className="font-medium">
                        {failedHeadline(item.failedStep)}.
                    </span>{' '}
                    {item.message}
                    {item.attempts > 1 && ` Tried ${item.attempts} times.`}
                </span>
            </p>
            <div className="flex shrink-0 gap-2">
                {item.canRetry && (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => actions.onRetry(item)}
                    >
                        <RotateCcw aria-hidden="true" />
                        Retry
                    </Button>
                )}
                {item.canSkip && <SkipButton item={item} actions={actions} />}
            </div>
        </div>
    );
}

/** Skip it, behind the consequence when skipping one loses data. */
function SkipButton({ item, actions }: { item: Item; actions: ItemActions }) {
    const busy = actions.busy === item.id;

    return item.skipWarning ? (
        <ConfirmPopover
            title={`Skip ${item.label}?`}
            consequence={item.skipWarning}
            confirmLabel="Skip it"
            tone="destructive"
            onConfirm={() => actions.onSkip(item, true)}
        >
            <Button size="sm" variant="ghost" disabled={busy}>
                Skip it
            </Button>
        </ConfirmPopover>
    ) : (
        <Button
            size="sm"
            variant="ghost"
            disabled={busy}
            onClick={() => actions.onSkip(item, false)}
        >
            Skip it
        </Button>
    );
}
