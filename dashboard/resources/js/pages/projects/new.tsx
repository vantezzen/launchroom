import { Head, Link, router } from '@inertiajs/react';
import { Check, GitBranch } from 'lucide-react';
import { useEffect, useEffectEvent, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Logo } from '@/components/logo';
import { FormErrors } from '@/components/patterns/form-errors';
import { MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { Section } from '@/components/patterns/section';
import { Status, StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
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
import {
    frameworkLogo,
    planParts,
} from '@/features/add-service/framework-logo';
import { repositoryLogo } from '@/features/git/providers';
import { DatabasePicker } from '@/features/new-project/database-picker';
import { DetectedPort } from '@/features/new-project/detected-port';
import { fillableKeys } from '@/features/new-project/env-example';
import { EnvExampleInputs } from '@/features/new-project/env-example-inputs';
import { OutsideServices } from '@/features/new-project/outside-services';
import type { EnvValue } from '@/features/new-project/env-example-inputs';
import { ImageImport } from '@/features/new-project/image-import';
import {
    fallbackApplies,
    ImportPlanAsks,
    laravelWithoutDatabase,
} from '@/features/new-project/import-plan-asks';
import type { DatabaseChoice } from '@/features/new-project/database-picker';
import { importErrorSubject } from '@/features/new-project/import-errors';
import type { SentImport } from '@/features/new-project/import-errors';
import { NewProjectStart } from '@/features/new-project/new-project-start';
import {
    NoServerNotice,
    needsServer,
    noServerReason,
} from '@/features/new-project/no-server-notice';
import {
    failureMessage,
    useRepositoryBranches,
    useRepositoryById,
    useRepositoryInspection,
} from '@/features/new-project/queries';
import { usePlanPreview } from '@/features/add-service/use-plan-preview';
import { readableError } from '@/lib/form-errors';
import { cn } from '@/lib/utils';
import { edit as gitSettings } from '@/routes/git';
import { importMethod, index as projectsIndex } from '@/routes/projects';
import { planPreview, store } from '@/routes/projects/import';
import { index as serversIndex } from '@/routes/servers';
import { plural } from '@/lib/format';
import { slugFrom } from '@/lib/slug';

type Repository = App.Data.Git.GitRepositoryData;
type Inspection = App.Data.Projects.RepositoryInspectionData;
type InspectedApp = App.Data.Projects.InspectedAppData;
type Preview = App.Data.Canvas.PlanPreviewData;
type Engine = App.Data.Canvas.DatabaseEngineOptionData;

type Props = {
    githubConnected: boolean;
    /** Connected providers (`github`, `gitlab`, `gitea`, `git`; docs/19). */
    providers: string[];
    installUrl: string | null;
    /** Owners and admins connect git providers (docs/19 §4). */
    canConnectGit: boolean;
    buildServerOnline: boolean;
    engines: Engine[];
    /** Whether the team has a server to deploy to (U06). */
    serverReadiness: App.Data.Projects.ServerReadinessData;
    /** Where a template would go (U27). */
    room?: App.Data.Templates.ServerRoomData | null;
    templates: App.Data.Templates.TemplateSummaryData[];
    categories: Record<string, string>;
};

type AppChoice = {
    rootDirectory: string;
    name: string;
    selected: boolean;
    /** Required secrets pasted here (RAILS_MASTER_KEY). */
    secrets?: Record<string, string>;
    /** `.env.example` values filled in here (U09a). */
    variables?: Record<string, EnvValue>;
    /** The port typed over the detected one; null: use the detected port. */
    port?: string | null;
    /** Outside services of its `.env.example` kept as nodes it connects to (D162). */
    externals?: string[];
};

/** What the import step reads first for each runtime, for the waiting line. */
const MANIFESTS: Record<string, string> = {
    node: 'package.json',
    php: 'composer.json',
    python: 'requirements.txt and pyproject.toml',
    ruby: 'the Gemfile',
    go: 'go.mod',
    rust: 'Cargo.toml',
    deno: 'deno.json',
    docker: 'the Dockerfile',
};

function readingLine(runtime: string): string {
    return MANIFESTS[runtime]
        ? `Reading ${MANIFESTS[runtime]}…`
        : 'Reading the repository…';
}

function validPort(value: string): number | null {
    const port = Number(value);

    return /^\d{1,5}$/.test(value) && port >= 1 && port <= 65535 ? port : null;
}

/** The port an app deploys with: the one typed over the detection, else the detected one. */
function appPort(
    choice: AppChoice,
    plan: Preview['plan'] | null,
): number | null {
    return choice.port != null ? validPort(choice.port) : (plan?.port ?? null);
}

function query(): URLSearchParams {
    return new URLSearchParams(window.location.search);
}

function remember(
    repository: string | null,
    branch: string | null,
    image: string | null = null,
): void {
    const params = new URLSearchParams();

    if (image !== null) {
        params.set('image', image);
    }

    if (repository) {
        params.set('repository', repository);
    }

    if (repository && branch) {
        params.set('branch', branch);
    }

    const search = params.toString();
    window.history.replaceState(
        window.history.state,
        '',
        `${window.location.pathname}${search ? `?${search}` : ''}`,
    );
}

function DetectionFailed({
    message,
    onRetry,
}: {
    message: string;
    onRetry: () => void;
}) {
    return (
        <span className="flex flex-col items-start gap-2" role="alert">
            <span className="flex items-start gap-1.5 text-status-error">
                <span className="mt-0.5 shrink-0">
                    <StatusIcon state="failed" />
                </span>
                <span className="max-w-[65ch] break-words">{message}</span>
            </span>
            <Button variant="outline" size="sm" onClick={onRetry}>
                Retry
            </Button>
        </span>
    );
}

function Checkbox({
    checked,
    onChange,
    label,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
}) {
    return (
        <label className="relative flex size-5 shrink-0 cursor-pointer items-center justify-center">
            <input
                type="checkbox"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
                aria-label={label}
                className="peer absolute inset-0 cursor-pointer opacity-0"
            />
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-5 items-center justify-center rounded-md border transition-colors duration-fast peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2',
                    checked
                        ? 'border-foreground bg-foreground text-background'
                        : 'border-border-strong bg-card',
                )}
            >
                {checked && <Check className="size-3.5" strokeWidth={3} />}
            </span>
        </label>
    );
}

function AppCard({
    repository,
    branch,
    app,
    choice,
    multiple,
    databases,
    engines,
    buildServerOnline,
    error,
    portError,
    skipped,
    onChange,
    onPlan,
    onToggleProcess,
}: {
    repository: string;
    branch: string;
    app: InspectedApp;
    choice: AppChoice;
    multiple: boolean;
    databases: DatabaseChoice[];
    engines: Engine[];
    buildServerOnline: boolean;
    error?: string;
    portError?: string;
    /** Suggested processes the user unchecked. */
    skipped: string[];
    onChange: (choice: AppChoice) => void;
    onPlan: (root: string, preview: Preview | null) => void;
    onToggleProcess: (name: string, run: boolean) => void;
}) {
    const {
        preview,
        error: previewError,
        retry: retryPreview,
    } = usePlanPreview(
        (retry) =>
            planPreview({
                query: {
                    repository,
                    branch,
                    rootDirectory: app.rootDirectory,
                    ...(retry ? { retry: '1' } : {}),
                },
            }).url,
        choice.selected
            ? `${repository}\0${branch}\0${app.rootDirectory}`
            : null,
    );
    const plan = preview?.plan ?? null;
    const processes = preview?.suggestions?.processes ?? [];

    const reportPlan = useEffectEvent(onPlan);

    useEffect(() => {
        reportPlan(app.rootDirectory, preview);
    }, [preview, app.rootDirectory]);

    const provided = app.envKeys.filter((key) =>
        databases.some(
            (db) =>
                db.selected &&
                db.connectTo.includes(app.rootDirectory) &&
                engines
                    .find((engine) => engine.engine === db.engine)
                    ?.provides.includes(key),
        ),
    );
    const fillable = fillableKeys(
        app.envKeys,
        provided,
        (plan?.requiredSecrets ?? []).map((secret) => secret.name),
    );

    let detection: ReactNode;

    if (!choice.selected) {
        detection = <span className="text-muted-foreground">Not imported</span>;
    } else if (previewError) {
        detection = (
            <DetectionFailed message={previewError} onRetry={retryPreview} />
        );
    } else if (!preview || preview.status === 'pending') {
        detection = (
            <Status
                state="progress"
                label={preview?.message ?? readingLine(app.runtime)}
                className="type-small text-muted-foreground"
            />
        );
    } else if (preview.status === 'ready' && plan) {
        detection = (
            <span className="text-muted-foreground">
                {planParts(plan).length > 0 ? (
                    <MetaLine>{planParts(plan)}</MetaLine>
                ) : (
                    'Detected'
                )}
            </span>
        );
    } else if (preview.status === 'unavailable' || !buildServerOnline) {
        detection = (
            <span className="text-muted-foreground">
                Detected with the first build
            </span>
        );
    } else {
        detection = (
            <DetectionFailed
                message={
                    preview.message ??
                    'Couldn’t detect how to build it. The first build will try again.'
                }
                onRetry={retryPreview}
            />
        );
    }

    return (
        <article
            className={cn(
                'flex flex-col gap-4 rounded-[14px] border bg-card p-5 shadow-card transition-opacity duration-base',
                !choice.selected && 'opacity-60',
            )}
        >
            <div className="flex items-start gap-4">
                <Logo
                    kind={frameworkLogo(plan?.framework, app.runtime)}
                    size={44}
                    name={choice.name}
                />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <div className="flex min-w-0 items-center gap-2">
                        <h3 className="truncate type-heading">
                            {plan?.framework ?? choice.name}
                        </h3>
                        {app.rootDirectory !== '' && (
                            <span className="truncate type-mono-small text-muted-foreground">
                                {app.rootDirectory}
                            </span>
                        )}
                    </div>
                    <p className="min-w-0 truncate type-small">{detection}</p>
                </div>
                {multiple && (
                    <Checkbox
                        checked={choice.selected}
                        onChange={(selected) =>
                            onChange({ ...choice, selected })
                        }
                        label={`Import ${choice.name}`}
                    />
                )}
            </div>

            {choice.selected && (
                <div className="flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-end">
                    <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                        <Label htmlFor={`app-${app.rootDirectory || 'root'}`}>
                            Service name
                        </Label>
                        <Input
                            id={`app-${app.rootDirectory || 'root'}`}
                            value={choice.name}
                            maxLength={63}
                            aria-invalid={error ? true : undefined}
                            onChange={(event) =>
                                onChange({
                                    ...choice,
                                    name: event.target.value,
                                })
                            }
                        />
                        {error && (
                            <p className="type-small text-status-error">
                                {error}
                            </p>
                        )}
                    </div>
                    {plan?.port != null && (
                        <div className="sm:w-56">
                            <DetectedPort
                                id={`port-${app.rootDirectory || 'root'}`}
                                detected={plan.port}
                                source="Detected"
                                value={choice.port ?? null}
                                onChange={(port) =>
                                    onChange({ ...choice, port })
                                }
                                error={portError}
                            />
                        </div>
                    )}
                </div>
            )}

            {choice.selected && provided.length > 0 && (
                <p className="-mt-1 type-small text-muted-foreground">
                    {provided.length === 1
                        ? `${provided[0]} comes from the database.`
                        : `${provided.length} settings from .env.example come from the database.`}
                </p>
            )}

            {choice.selected && (
                <ImportPlanAsks
                    plan={plan}
                    root={app.rootDirectory}
                    secrets={choice.secrets ?? {}}
                    onSecrets={(secrets) => onChange({ ...choice, secrets })}
                    withoutDatabase={laravelWithoutDatabase(
                        plan,
                        databases,
                        engines,
                        app.rootDirectory,
                    )}
                />
            )}

            {choice.selected && (
                <EnvExampleInputs
                    id={app.rootDirectory || 'root'}
                    path={app.envExample}
                    keys={fillable}
                    values={choice.variables ?? {}}
                    onChange={(variables) => onChange({ ...choice, variables })}
                />
            )}

            {choice.selected && app.externals.length > 0 && (
                <OutsideServices
                    found={app.externals}
                    kept={choice.externals ?? []}
                    onChange={(externals) => onChange({ ...choice, externals })}
                />
            )}

            {choice.selected && processes.length > 0 && (
                <div className="flex flex-col gap-2 border-t pt-4">
                    <span className="type-label text-muted-foreground">
                        Also run
                    </span>
                    <ul className="flex flex-col gap-2">
                        {processes.map((process) => {
                            const run = !skipped.includes(process.name);

                            return (
                                <li
                                    key={process.name}
                                    className="flex items-center gap-3"
                                >
                                    <Checkbox
                                        checked={run}
                                        onChange={(next) =>
                                            onToggleProcess(process.name, next)
                                        }
                                        label={`Also run ${process.name}`}
                                    />
                                    <span className="type-body">
                                        {process.name}
                                    </span>
                                    <code className="min-w-0 truncate type-mono-small text-muted-foreground">
                                        {process.command.join(' ')}
                                    </code>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </article>
    );
}

export default function ImportRepository({
    githubConnected,
    providers,
    installUrl,
    canConnectGit,
    buildServerOnline,
    engines,
    serverReadiness,
    room = null,
    templates,
    categories,
}: Props) {
    const [repository, setRepository] = useState<{
        id: string;
        fullName: string;
        defaultBranch: string | null;
        serverKind: string;
    } | null>(null);
    const [branch, setBranch] = useState<string>('');
    const [apps, setApps] = useState<AppChoice[]>([]);
    const [databases, setDatabases] = useState<DatabaseChoice[]>([]);
    const [plans, setPlans] = useState<Record<string, Preview | null>>({});
    const [skippedProcesses, setSkippedProcesses] = useState<
        Record<string, string[]>
    >({});
    const [name, setName] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    // What the errors' list positions refer to, whatever is picked since.
    const [sent, setSent] = useState<SentImport | null>(null);
    const [deploying, setDeploying] = useState(false);
    // "Deploy an image" (U04): `?image=…` keeps the step on reload and Back.
    const [image, setImage] = useState<string | null>(() =>
        typeof window === 'undefined' ? null : query().get('image'),
    );

    const openImage = (value: string) => {
        setImage(value);
        remember(null, null, value);
    };

    const choose = (picked: Repository, pickedBranch?: string | null) => {
        const nextBranch = pickedBranch || picked.defaultBranch || 'main';
        setRepository({
            id: picked.id,
            fullName: picked.fullName,
            defaultBranch: picked.defaultBranch,
            serverKind: picked.serverKind,
        });
        setBranch(nextBranch);
        setName(slugFrom(picked.fullName.split('/').pop() ?? '', 'project'));

        return nextBranch;
    };

    const pick = (picked: Repository, pickedBranch?: string | null) => {
        remember(picked.id, choose(picked, pickedBranch));
    };

    // Back/reload keep the picked repository (`?repository=…&branch=…`).
    const [restoring, setRestoring] = useState(() =>
        typeof window === 'undefined'
            ? null
            : {
                  repository: query().get('repository'),
                  branch: query().get('branch'),
              },
    );
    const restored = useRepositoryById(restoring?.repository ?? null);

    if (restoring && (!restoring.repository || !restored.isPending)) {
        setRestoring(null);

        if (restored.data) {
            choose(restored.data, restoring.branch);
        }
    }

    const restoreError = failureMessage(
        restored.error,
        'The repository list didn’t load.',
    );

    useEffect(() => {
        if (restoreError) {
            toast.error(`Couldn’t reopen the repository. ${restoreError}`);
        }
    }, [restoreError]);

    const branchesQuery = useRepositoryBranches(repository?.id ?? null);
    const branches = branchesQuery.data ?? null;
    const branchesError = failureMessage(
        branchesQuery.error,
        'The branches didn’t load.',
    );
    const inspectionQuery = useRepositoryInspection(
        repository?.id ?? null,
        branch,
    );
    const inspection = inspectionQuery.data ?? null;
    const inspectError = failureMessage(
        inspectionQuery.error,
        'Reading the repository failed.',
    );

    // A new answer seeds the editable choices (apps, databases, plans).
    const [seededFrom, setSeededFrom] = useState<Inspection | null>(null);

    if (inspection && inspection !== seededFrom) {
        const data = inspection;
        setSeededFrom(data);
        setPlans({});
        setSkippedProcesses({});
        setApps(
            data.apps.map((app) => ({
                rootDirectory: app.rootDirectory,
                name: slugFrom(app.name),
                selected: app.selected,
                externals: app.externals.map((external) => external.preset),
            })),
        );
        setDatabases(
            data.databases.map((db) => ({
                key: db.engine,
                engine: db.engine,
                name: db.engine,
                reason: db.reason,
                connectTo: db.apps,
                selected: true,
            })),
        );
    }

    // Databases the plan found in the code join the `.env.example` ones,
    // merged by engine (one database per engine, connected to every app
    // that needs it).
    const mergeSuggestedDatabases = (
        root: string,
        suggested: App.Data.Projects.SuggestedDatabaseData[],
    ) => {
        if (suggested.length === 0) {
            return;
        }

        setDatabases((current) => {
            let next = current;

            for (const db of suggested) {
                if (!fallbackApplies(db, next, engines, root)) {
                    continue;
                }

                const apps = db.apps.length > 0 ? db.apps : [root];
                const existing = next.find((item) => item.engine === db.engine);

                if (existing) {
                    const missing = apps.filter(
                        (app) => !existing.connectTo.includes(app),
                    );

                    if (missing.length > 0) {
                        next = next.map((item) =>
                            item === existing
                                ? {
                                      ...item,
                                      connectTo: [
                                          ...item.connectTo,
                                          ...missing,
                                      ],
                                  }
                                : item,
                        );
                    }
                } else {
                    next = [
                        ...next,
                        {
                            key: db.engine,
                            engine: db.engine,
                            name: db.engine,
                            reason: db.reason,
                            connectTo: apps,
                            selected: true,
                        },
                    ];
                }
            }

            return next;
        });
    };

    const selectedApps = apps.filter((app) => app.selected);
    const selectedDatabases = databases.filter((db) => db.selected);

    const summary = useMemo(() => {
        const parts = [plural(selectedApps.length, 'app')];

        if (selectedDatabases.length > 0) {
            parts.push(plural(selectedDatabases.length, 'database'));
        }

        return parts.join(' and ');
    }, [selectedApps.length, selectedDatabases.length]);

    const deploy = (deployNow: boolean) => {
        if (!repository) {
            return;
        }

        setDeploying(true);
        setErrors({});
        const payload = {
            name,
            repository: repository.id,
            branch,
            deploy: deployNow,
            apps: selectedApps.map((app) => {
                const plan = plans[app.rootDirectory]?.plan ?? null;

                return {
                    name: app.name,
                    rootDirectory: app.rootDirectory || null,
                    port: appPort(app, plan),
                    framework: plan?.framework ?? null,
                    externals: app.externals ?? [],
                    variables: Object.entries(app.variables ?? {})
                        .filter(([, entry]) => entry.value !== '')
                        .map(([key, entry]) => ({
                            key,
                            value: entry.value,
                            secret: entry.secret,
                        })),
                    secrets: Object.fromEntries(
                        Object.entries(app.secrets ?? {}).filter(
                            ([key, value]) =>
                                value !== '' &&
                                (plan?.requiredSecrets ?? []).some(
                                    (secret) => secret.name === key,
                                ),
                        ),
                    ),
                    // Suggested workers the user kept (each becomes a
                    // worker service).
                    processes: (
                        plans[app.rootDirectory]?.suggestions?.processes ?? []
                    )
                        .filter(
                            (process) =>
                                !(
                                    skippedProcesses[app.rootDirectory] ?? []
                                ).includes(process.name),
                        )
                        .map((process) => ({
                            name: process.name,
                            command: process.command,
                        })),
                };
            }),
            databases: selectedDatabases.map((db) => ({
                engine: db.engine,
                name: db.name,
                connectTo: db.connectTo.filter((root) =>
                    selectedApps.some((app) => app.rootDirectory === root),
                ),
            })),
        };
        setSent(payload);
        router.post(store().url, payload, {
            onError: (failed) => setErrors(failed),
            onFinish: () => setDeploying(false),
        });
    };

    const reset = () => {
        setRepository(null);
        setSeededFrom(null);
        setApps([]);
        setDatabases([]);
        remember(null, null);
    };

    // The fields below that show their own error; FormErrors has the rest.
    const shownErrors = [
        'name',
        ...selectedApps.flatMap((app, index) => [
            `apps.${index}.name`,
            // The port has a field only once it is changed.
            ...(app.port != null ? [`apps.${index}.port`] : []),
        ]),
    ];

    const errorFor = (index: number, field: string): string | undefined => {
        const path = `apps.${index}.${field}`;

        return shownErrors.includes(path) && errors[path]
            ? readableError(path, errors[path])
            : undefined;
    };

    if (image !== null && !repository) {
        return (
            <>
                <Head title="Deploy an image" />
                <ImageImport
                    initialImage={image}
                    readiness={serverReadiness}
                    onBack={() => {
                        setImage(null);
                        remember(null, null);
                    }}
                    onImageChange={(value) => remember(null, null, value)}
                />
            </>
        );
    }

    if (!repository) {
        return (
            <>
                <Head title="New project" />
                <NewProjectStart
                    readiness={serverReadiness}
                    room={room}
                    onImage={openImage}
                    providers={providers}
                    installUrl={installUrl}
                    githubConnected={githubConnected}
                    canConnectGit={canConnectGit}
                    templates={templates}
                    categories={categories}
                    onPick={(picked, pickedBranch) =>
                        pick(picked, pickedBranch)
                    }
                />
            </>
        );
    }

    const badPort = selectedApps.some(
        (app) => app.port != null && validPort(app.port) === null,
    );
    // Beside the disabled buttons (U06, U12): why they can't be pressed.
    const createReason =
        selectedApps.length === 0
            ? 'Pick at least one app.'
            : name.trim() === ''
              ? 'Give the project a name.'
              : badPort
                ? 'Enter a port from 1 to 65535.'
                : null;
    const deployReason = needsServer(serverReadiness)
        ? noServerReason(serverReadiness)
        : null;

    const found = inspection
        ? [
              plural(inspection.apps.length, 'app'),
              ...(inspection.databases.length > 0
                  ? [plural(inspection.databases.length, 'database')]
                  : []),
          ].join(' and ')
        : null;

    return (
        <>
            <Head title={`Import ${repository.fullName}`} />
            <Page size="narrow">
                <PageHeader
                    title={`Import ${repository.fullName.split('/').pop()}`}
                    description={
                        found
                            ? `Detected ${found}.`
                            : 'Reading package.json, composer.json, Dockerfile…'
                    }
                    media={
                        <Logo
                            kind={repositoryLogo(
                                repository.serverKind,
                                repository.fullName,
                            )}
                            size={44}
                            decorative
                        />
                    }
                    actions={
                        <Button variant="ghost" size="sm" onClick={reset}>
                            Change repository
                        </Button>
                    }
                />

                {needsServer(serverReadiness) && (
                    <NoServerNotice readiness={serverReadiness} />
                )}

                <Section
                    title="Apps"
                    description={
                        inspection && inspection.apps.length > 1
                            ? 'Pick the ones to deploy.'
                            : undefined
                    }
                    actions={
                        <Select
                            value={branch}
                            onValueChange={(value) => {
                                setBranch(value);
                                remember(repository.id, value);
                            }}
                        >
                            <SelectTrigger
                                size="sm"
                                aria-label="Branch"
                                className="h-8 gap-1.5 font-mono text-[12px]"
                            >
                                <GitBranch
                                    aria-hidden="true"
                                    className="size-3.5 text-muted-foreground"
                                />
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {branchesError && (
                                    <p
                                        role="alert"
                                        className="px-2 py-1.5 type-small text-status-error"
                                    >
                                        {branchesError}
                                    </p>
                                )}
                                {(branches ?? [branch]).map((item) => (
                                    <SelectItem
                                        key={item}
                                        value={item}
                                        className="font-mono text-[12px]"
                                    >
                                        {item}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    }
                >
                    {inspectError ? (
                        <div className="flex flex-col items-start gap-3 rounded-[14px] border border-dashed p-6">
                            <p className="type-body text-status-error">
                                {inspectError}
                            </p>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => void inspectionQuery.refetch()}
                            >
                                Try again
                            </Button>
                        </div>
                    ) : !inspection ? (
                        <div
                            role="status"
                            className="flex items-center gap-4 rounded-[14px] border bg-card p-5 shadow-card"
                        >
                            <span className="flex size-11 items-center justify-center rounded-[11px] border bg-recessed">
                                <Spinner />
                            </span>
                            <div className="flex flex-col">
                                <span className="type-label">
                                    {repository.fullName}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    Reading the file list of {branch}…
                                </span>
                            </div>
                        </div>
                    ) : (
                        <div className="flex flex-col gap-3">
                            {inspection.apps.map((app, index) => (
                                <AppCard
                                    key={`${branch}:${app.rootDirectory}`}
                                    repository={repository.id}
                                    branch={branch}
                                    app={app}
                                    choice={apps[index]}
                                    multiple={inspection.apps.length > 1}
                                    databases={databases}
                                    engines={engines}
                                    buildServerOnline={buildServerOnline}
                                    error={errorFor(
                                        selectedApps.indexOf(apps[index]),
                                        'name',
                                    )}
                                    portError={errorFor(
                                        selectedApps.indexOf(apps[index]),
                                        'port',
                                    )}
                                    onChange={(next) =>
                                        setApps((current) =>
                                            current.map((item, i) =>
                                                i === index ? next : item,
                                            ),
                                        )
                                    }
                                    onPlan={(root, preview) => {
                                        setPlans((current) =>
                                            current[root] === preview
                                                ? current
                                                : {
                                                      ...current,
                                                      [root]: preview,
                                                  },
                                        );
                                        mergeSuggestedDatabases(
                                            root,
                                            preview?.suggestions?.databases ??
                                                [],
                                        );
                                    }}
                                    skipped={
                                        skippedProcesses[app.rootDirectory] ??
                                        []
                                    }
                                    onToggleProcess={(process, run) =>
                                        setSkippedProcesses((current) => {
                                            const list = (
                                                current[app.rootDirectory] ?? []
                                            ).filter(
                                                (name) => name !== process,
                                            );

                                            return {
                                                ...current,
                                                [app.rootDirectory]: run
                                                    ? list
                                                    : [...list, process],
                                            };
                                        })
                                    }
                                />
                            ))}
                            {!buildServerOnline && (
                                <p className="type-small text-muted-foreground">
                                    No build server is online, so detection
                                    happens with the first build.{' '}
                                    <Link
                                        href={serversIndex()}
                                        className="text-foreground underline underline-offset-4"
                                    >
                                        Servers
                                    </Link>
                                </p>
                            )}
                        </div>
                    )}
                </Section>

                {inspection && (
                    <Section
                        title="Databases"
                        description={
                            databases.some((db) => db.reason)
                                ? 'Found in your code and .env.example, connected for you.'
                                : undefined
                        }
                    >
                        <DatabasePicker
                            engines={engines}
                            databases={databases}
                            apps={apps}
                            frameworks={[
                                ...Object.values(plans).map(
                                    (preview) => preview?.plan?.framework ?? '',
                                ),
                                ...inspection.apps.map((app) => app.runtime),
                            ].filter(Boolean)}
                            processes={Object.values(plans).flatMap((preview) =>
                                (preview?.suggestions?.processes ?? []).map(
                                    (process) =>
                                        `${process.name} ${process.command.join(' ')}`,
                                ),
                            )}
                            onChange={setDatabases}
                        />
                    </Section>
                )}

                {inspection && (
                    <Section title="Name and deploy">
                        <div className="flex flex-col gap-5 rounded-[14px] border bg-card p-5 shadow-card">
                            <div className="flex flex-col gap-1.5">
                                <Label htmlFor="project-name">
                                    Project name
                                </Label>
                                <Input
                                    id="project-name"
                                    value={name}
                                    maxLength={100}
                                    onChange={(event) =>
                                        setName(event.target.value)
                                    }
                                    aria-invalid={
                                        errors.name ? true : undefined
                                    }
                                />
                                {errors.name && (
                                    <p className="type-small text-status-error">
                                        {errors.name}
                                    </p>
                                )}
                            </div>
                            <FormErrors
                                errors={errors}
                                shown={shownErrors}
                                subject={(path) =>
                                    importErrorSubject(sent, path)
                                }
                                title="The project wasn’t created"
                            />
                            <div className="flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-center sm:justify-between">
                                <div className="flex flex-col gap-1 type-small text-muted-foreground">
                                    <p>
                                        {summary} in production, tracking{' '}
                                        <span className="type-mono-small text-foreground">
                                            {branch}
                                        </span>
                                        .
                                    </p>
                                    {repository.serverKind === 'git' && (
                                        <p>
                                            New commits are picked up within a
                                            minute.{' '}
                                            {!githubConnected &&
                                                canConnectGit &&
                                                repository.fullName.startsWith(
                                                    'github.com/',
                                                ) && (
                                                    <Link
                                                        href={gitSettings()}
                                                        className="text-foreground underline-offset-4 hover:underline"
                                                    >
                                                        Connect GitHub for
                                                        instant deploys and
                                                        previews
                                                    </Link>
                                                )}
                                        </p>
                                    )}
                                </div>
                                <div className="flex shrink-0 flex-wrap gap-2 sm:justify-end">
                                    <Button
                                        variant="outline"
                                        onClick={() => deploy(false)}
                                        disabled={
                                            deploying ||
                                            selectedApps.length === 0 ||
                                            name.trim() === '' ||
                                            badPort
                                        }
                                    >
                                        Create without deploying
                                    </Button>
                                    <Button
                                        onClick={() => deploy(true)}
                                        disabled={
                                            deploying ||
                                            selectedApps.length === 0 ||
                                            name.trim() === '' ||
                                            badPort ||
                                            needsServer(serverReadiness)
                                        }
                                    >
                                        {deploying && <Spinner />}
                                        Create and deploy
                                    </Button>
                                </div>
                            </div>
                            {(createReason ?? deployReason) && (
                                <p
                                    aria-live="polite"
                                    className="-mt-2 type-small text-muted-foreground sm:text-right"
                                >
                                    {createReason ?? deployReason}
                                </p>
                            )}
                        </div>
                    </Section>
                )}
            </Page>
        </>
    );
}

ImportRepository.layout = {
    breadcrumbs: [
        { title: 'Projects', href: projectsIndex() },
        { title: 'New project', href: importMethod() },
    ],
};
