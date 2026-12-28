import {
    ChevronDown,
    Container,
    HeartPulse,
    Hammer,
    KeyRound,
    ListChecks,
    Play,
    Server,
} from 'lucide-react';
import { useEffect, useEffectEvent, useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Logo } from '@/components/logo';
import { MetaLine } from '@/components/patterns/meta-line';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Field } from '@/features/add-service/fields';
import {
    frameworkLogo,
    planParts,
} from '@/features/add-service/framework-logo';
import { usePlanPreview } from '@/features/add-service/use-plan-preview';
import {
    AppPortField,
    BuildCommandField,
    InstallCommandField,
    StartCommandField,
    commandProblem,
    portProblem,
} from '@/features/service-settings/command-fields';
import { OverrideRow } from '@/features/service-settings/override-row';
import { PlanWarnings } from '@/features/service-settings/plan-warnings';
import { missingKeys } from '@/features/variables/draft';
import type { DraftRow } from '@/features/variables/draft';
import { plural } from '@/lib/format';
import { validPort } from '@/lib/port';
import { cn } from '@/lib/utils';
import { planPreview } from '@/routes/projects/import';
import { buildFacts, isStaticSite, manifestOf } from './build-facts';
import type { BuildFact } from './build-facts';
import { OutsideServices } from './outside-services';
import { cleanFolder, folderProblem } from './repository-draft';
import type { AppDraft } from './repository-draft';

type InspectedApp = App.Data.Projects.InspectedAppData;
type Preview = App.Data.Canvas.PlanPreviewData;

/** What detection of an app says, apart from the plan itself. */
export type Detection = { preview: Preview | null; error: string | null };

export function isReading({ preview, error }: Detection): boolean {
    return error === null && (preview === null || preview.status === 'pending');
}

const RUNTIME_OF_PROVIDER: Record<string, string> = {
    golang: 'go',
    staticfile: '',
};

/** The plan, once there is one: a failed detection answers with an empty one. */
export function planOf(preview: Preview | null | undefined) {
    return preview?.status === 'ready' ? preview.plan : null;
}

function runtimeOf(app: InspectedApp | null, preview: Preview | null): string {
    const provider = preview?.plan?.provider ?? '';

    return (
        // `app`: the file list isn't known, as with a plain git server.
        (app?.runtime !== 'app' && app?.runtime) ||
        (preview?.plan?.builder === 'dockerfile'
            ? 'docker'
            : (RUNTIME_OF_PROVIDER[provider] ?? provider))
    );
}

export function appLogo(
    app: InspectedApp | null,
    detection: Detection | undefined,
): string {
    return frameworkLogo(
        detection?.preview?.plan?.framework,
        runtimeOf(app, detection?.preview ?? null),
    );
}

/**
 * One app of the repository (docs/08 §13.3): what it is, how it builds,
 * starts and is checked in plain words, and its build settings on the
 * fields of the service's own settings. With several apps it folds, says
 * what is missing and holds its own variables.
 */
export function AppCard({
    repository,
    branch,
    app,
    inspected,
    several,
    open,
    onOpenChange,
    settings,
    onSettingsChange,
    onDetection,
    canDetect,
    rows,
    onChange,
    errors,
    children,
}: {
    repository: string;
    branch: string;
    app: AppDraft;
    inspected: InspectedApp | null;
    several: boolean;
    /** Several apps: whether the card is unfolded. */
    open: boolean;
    onOpenChange: (open: boolean) => void;
    settings: boolean;
    onSettingsChange: (open: boolean) => void;
    onDetection: (id: string, detection: Detection) => void;
    /** Whether a server can read the repository now. */
    canDetect: boolean;
    rows: DraftRow[];
    onChange: (change: Partial<AppDraft>) => void;
    /** Messages of a rejected form by field of the app. */
    errors: Record<string, string>;
    /** Its variables, with several apps. */
    children?: ReactNode;
}) {
    const id = useId();
    const valid = folderProblem(app.folder) === null;
    const { preview, error, retry } = usePlanPreview(
        (again) =>
            planPreview({
                query: {
                    repository,
                    branch,
                    rootDirectory: app.folder,
                    ...(again ? { retry: '1' } : {}),
                },
            }).url,
        app.selected && valid
            ? `${repository}\0${branch}\0${app.folder}`
            : null,
    );
    const report = useEffectEvent(onDetection);

    useEffect(() => {
        report(app.id, { preview, error });
    }, [app.id, preview, error]);

    const plan = planOf(preview);
    const reading = canDetect && isReading({ preview, error });
    const runtime = runtimeOf(inspected, preview);
    const manifest = manifestOf(runtime, plan?.packageManager);
    const missing = missingKeys(rows).length;
    const unfolded = !several || (open && app.selected);
    const known = plan?.framework ?? null;
    const title = several
        ? app.name || 'App'
        : reading
          ? 'Reading the repository'
          : plan && isStaticSite(plan)
            ? known === null || known === 'Static site'
                ? 'Static website'
                : `${known} website`
            : (known ?? (runtime === 'docker' ? 'Dockerfile' : 'App'));
    const needed =
        several && app.selected && missing > 0 && !unfolded
            ? `${plural(missing, 'variable')} needed`
            : null;
    const subtitle = several ? (
        !app.selected ? (
            'Not deployed'
        ) : reading ? (
            'Reading the build settings'
        ) : plan && planParts(plan).length > 0 ? (
            <MetaLine>{planParts(plan)}</MetaLine>
        ) : (
            'Detected with the first build'
        )
    ) : reading ? (
        'Variables can be added meanwhile.'
    ) : plan && isStaticSite(plan) ? (
        'Static files, no server process'
    ) : manifest && plan ? (
        `Found in ${manifest}`
    ) : null;

    return (
        <article
            aria-label={several ? title : undefined}
            className="overflow-hidden rounded-[14px] border bg-card shadow-card"
        >
            <Collapsible open={settings} onOpenChange={onSettingsChange}>
                <div className="flex flex-col px-4 py-4 sm:px-5 sm:py-[18px]">
                    <div className="flex items-center gap-3.5">
                        {several && (
                            <Checkbox
                                checked={app.selected}
                                aria-label={`Deploy ${title}`}
                                className="size-[18px] rounded-[6px]"
                                onCheckedChange={(checked) => {
                                    onChange({ selected: checked === true });
                                    onOpenChange(checked === true);
                                }}
                            />
                        )}
                        {reading && !several ? (
                            <span className="flex size-11 shrink-0 items-center justify-center rounded-[11px] border bg-card">
                                <Spinner />
                            </span>
                        ) : (
                            <Logo
                                kind={frameworkLogo(known, runtime)}
                                size={44}
                                name={title}
                                decorative
                                className={cn(!app.selected && 'opacity-55')}
                            />
                        )}
                        <div
                            className={cn(
                                'flex min-w-0 flex-1 flex-col',
                                !app.selected && 'opacity-55',
                            )}
                        >
                            <h3 className="flex min-w-0 flex-wrap items-baseline gap-x-2 type-heading">
                                <span className="truncate">{title}</span>
                                {several && app.folder !== '' && (
                                    <code className="truncate type-mono-small font-normal text-muted-foreground">
                                        {app.folder}
                                    </code>
                                )}
                            </h3>
                            {subtitle && (
                                <p
                                    className="type-small text-muted-foreground"
                                    role={reading ? 'status' : undefined}
                                >
                                    {subtitle}
                                </p>
                            )}
                            {needed && (
                                <p className="type-small font-medium text-status-progress sm:hidden">
                                    {needed}
                                </p>
                            )}
                        </div>
                        {several ? (
                            <>
                                {needed && (
                                    <span className="hidden h-6 shrink-0 items-center gap-1.5 rounded-full bg-status-progress-soft px-2.5 type-small font-medium text-status-progress sm:inline-flex">
                                        <KeyRound
                                            aria-hidden="true"
                                            className="size-3"
                                        />
                                        {needed}
                                    </span>
                                )}
                                {app.selected && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        aria-expanded={unfolded}
                                        aria-controls={`${id}-details`}
                                        aria-label={`Details of ${title}`}
                                        onClick={() => onOpenChange(!open)}
                                    >
                                        <ChevronDown
                                            aria-hidden="true"
                                            className={cn(
                                                'transition-transform duration-fast motion-reduce:transition-none',
                                                unfolded && 'rotate-180',
                                            )}
                                        />
                                    </Button>
                                )}
                            </>
                        ) : (
                            <SettingsTrigger open={settings} />
                        )}
                    </div>

                    {unfolded && (
                        <div
                            id={`${id}-details`}
                            className="mt-4 flex flex-col gap-2.5 border-t pt-3.5"
                        >
                            {reading ? (
                                <ReadingSteps
                                    message={preview?.message ?? null}
                                    manifest={manifest}
                                    envExample={inspected?.envExample ?? null}
                                />
                            ) : plan ? (
                                <>
                                    <Facts
                                        facts={buildFacts(plan, {
                                            install: app.install,
                                            build: app.build,
                                            start: app.start,
                                            port:
                                                app.port === null
                                                    ? null
                                                    : validPort(app.port),
                                        })}
                                    />
                                    <PlanWarnings
                                        warnings={plan.warnings}
                                        className="mt-1.5 border-t pt-3.5"
                                    />
                                </>
                            ) : (
                                <NotDetected
                                    canDetect={canDetect}
                                    message={error ?? preview?.message ?? null}
                                    detail={preview?.detail ?? null}
                                    failed={
                                        error !== null ||
                                        preview?.status === 'failed'
                                    }
                                    onRetry={retry}
                                />
                            )}
                            {several && (
                                <SettingsTrigger
                                    open={settings}
                                    className="-mb-1 -ml-2.5 self-start"
                                />
                            )}
                        </div>
                    )}
                </div>

                {unfolded && (
                    <CollapsibleContent className="divide-y border-t">
                        <div className="px-5 py-4">
                            <Field
                                id={`${id}-name`}
                                label="Service name"
                                error={errors.name}
                            >
                                <Input
                                    id={`${id}-name`}
                                    value={app.name}
                                    maxLength={63}
                                    aria-invalid={
                                        errors.name ? true : undefined
                                    }
                                    onChange={(event) =>
                                        onChange({ name: event.target.value })
                                    }
                                />
                            </Field>
                        </div>
                        <FolderField
                            key={app.folder}
                            app={app}
                            error={errors.rootDirectory}
                            onChange={(folder) =>
                                onChange({ folder, port: null })
                            }
                        />
                        <InstallCommandField
                            detected={plan?.installCommand ?? null}
                            value={app.install}
                            onChange={(install) => onChange({ install })}
                            error={errors.installCommand}
                        />
                        <BuildCommandField
                            detected={plan?.buildCommand ?? null}
                            value={app.build}
                            onChange={(build) => onChange({ build })}
                            error={errors.buildCommand}
                        />
                        <StartCommandField
                            detected={plan?.startCommand ?? null}
                            value={app.start}
                            onChange={(start) => onChange({ start })}
                            error={
                                errors.startCommand ??
                                commandProblem(app.start) ??
                                undefined
                            }
                        />
                        <AppPortField
                            detected={plan?.port ? String(plan.port) : null}
                            value={app.port}
                            onChange={(port) => onChange({ port })}
                            error={
                                errors.port ??
                                portProblem(app.port) ??
                                undefined
                            }
                        />
                        {(inspected?.externals.length ?? 0) > 0 && (
                            <div className="px-5 pb-4">
                                <OutsideServices
                                    found={inspected?.externals ?? []}
                                    kept={app.externals}
                                    onChange={(externals) =>
                                        onChange({ externals })
                                    }
                                />
                            </div>
                        )}
                    </CollapsibleContent>
                )}
            </Collapsible>
            {unfolded && children && <div className="border-t">{children}</div>}
        </article>
    );
}

/** Opens the settings under a card; stands in a `Collapsible`. */
export function SettingsTrigger({
    open,
    label = 'Build settings',
    className,
}: {
    open: boolean;
    label?: string;
    className?: string;
}) {
    return (
        <CollapsibleTrigger asChild>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                className={cn('shrink-0', className)}
            >
                {label}
                <ChevronDown
                    aria-hidden="true"
                    className={cn(
                        'transition-transform duration-fast motion-reduce:transition-none',
                        open && 'rotate-180',
                    )}
                />
            </Button>
        </CollapsibleTrigger>
    );
}

/** Detection starts again for a new folder, so it changes on Enter or when the field is left. */
function FolderField({
    app,
    error,
    onChange,
}: {
    app: AppDraft;
    error?: string;
    onChange: (folder: string) => void;
}) {
    const [typed, setTyped] = useState<string | null>(
        app.folder === app.id ? null : app.folder,
    );
    const problem = typed === null ? null : folderProblem(cleanFolder(typed));

    return (
        <div
            onBlur={() => {
                if (typed !== null && problem === null) {
                    const folder = cleanFolder(typed);

                    if (folder !== app.folder) {
                        onChange(folder);
                    }
                }
            }}
            onKeyDown={(event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    (event.target as HTMLElement).blur();
                }
            }}
        >
            <OverrideRow
                label="Root directory"
                source={app.id === '' ? 'Repository root' : 'Detected'}
                detected={`/${app.id}`}
                value={typed}
                placeholder="apps/web"
                helper="The folder launchroom builds, for a repository with several apps."
                onChange={(folder) => {
                    if (folder === null) {
                        setTyped(null);
                        onChange(app.id);
                    } else {
                        setTyped(folder === `/${app.id}` ? app.id : folder);
                    }
                }}
                error={error ?? problem ?? undefined}
            />
        </div>
    );
}

const FACT_ICONS = {
    build: Hammer,
    serve: Server,
    start: Play,
    check: HeartPulse,
    image: Container,
    release: ListChecks,
};

export function Facts({ facts }: { facts: BuildFact[] }) {
    return (
        <dl className="flex flex-col gap-2.5">
            {facts.map((fact) => {
                const Icon = FACT_ICONS[fact.kind];

                return (
                    <div key={fact.label} className="flex gap-2.5 type-body">
                        <Icon
                            aria-hidden="true"
                            className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                        />
                        <dt className="w-14 shrink-0 font-medium">
                            {fact.label}
                        </dt>
                        <dd className="min-w-0 text-muted-foreground">
                            {fact.parts.map((part, index) =>
                                typeof part === 'string' ? (
                                    part
                                ) : (
                                    <code
                                        key={index}
                                        title={part.title}
                                        className="rounded-[5px] bg-hover px-1.5 py-px type-mono-small [overflow-wrap:anywhere] text-foreground"
                                    >
                                        {part.code}
                                    </code>
                                ),
                            )}
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}

function ReadingSteps({
    message,
    manifest,
    envExample,
}: {
    message: string | null;
    manifest: string | null;
    envExample: string | null;
}) {
    return (
        <ul className="flex flex-col gap-2.5 type-body">
            <li className="flex items-center gap-2.5">
                <StatusIcon state="active" />
                {envExample
                    ? 'Found the app and .env.example'
                    : manifest
                      ? 'Found the app'
                      : 'Found the repository'}
            </li>
            <li className="flex items-center gap-2.5">
                <Spinner className="size-3.5" />
                {message ??
                    (manifest ? `Reading ${manifest}` : 'Reading the code')}
            </li>
            <li className="flex items-center gap-2.5 text-muted-foreground">
                <StatusIcon state="idle" />
                Build and start commands
            </li>
        </ul>
    );
}

function NotDetected({
    canDetect,
    message,
    detail,
    failed,
    onRetry,
}: {
    canDetect: boolean;
    message: string | null;
    detail: string | null;
    failed: boolean;
    onRetry: () => void;
}) {
    if (!failed) {
        return (
            <p className="type-body text-muted-foreground">
                {canDetect && message
                    ? message
                    : 'The first build detects how to build and start it.'}
            </p>
        );
    }

    return (
        <div role="alert" className="flex flex-col items-start gap-2.5">
            <p className="flex max-w-[65ch] items-start gap-2 type-body">
                <span className="flex h-5 shrink-0 items-center">
                    <StatusIcon state="warning" />
                </span>
                {message ??
                    'launchroom couldn’t read how to build it. The first build tries again.'}
            </p>
            {detail && (
                <details className="max-w-full type-small text-muted-foreground">
                    <summary className="cursor-pointer rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                        Details
                    </summary>
                    <code className="mt-1.5 block type-mono-small [overflow-wrap:anywhere] whitespace-pre-wrap">
                        {detail}
                    </code>
                </details>
            )}
            <Button type="button" variant="outline" size="sm" onClick={onRetry}>
                Read again
            </Button>
        </div>
    );
}
