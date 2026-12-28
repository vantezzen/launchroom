import { router } from '@inertiajs/react';
import { GitBranch } from 'lucide-react';
import { useState } from 'react';
import { Logo } from '@/components/logo';
import { FormErrors } from '@/components/patterns/form-errors';
import { Section } from '@/components/patterns/section';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { repositoryLogo } from '@/features/git/providers';
import { draftRows } from '@/features/variables/draft';
import {
    DraftVariableActions,
    DraftVariables,
} from '@/features/variables/draft-variables';
import { formatArgv } from '@/lib/argv';
import { readableError } from '@/lib/form-errors';
import { plural } from '@/lib/format';
import { slugFrom } from '@/lib/slug';
import { importMethod } from '@/routes/projects';
import { store } from '@/routes/projects/import';
import { AppCard, appLogo, isReading, planOf } from './app-card';
import type { Detection } from './app-card';
import { BackgroundSection } from './background-section';
import { CARD, CheckLayout, serverReason } from './check-layout';
import {
    laravelWithoutDatabase,
    mergeDatabases,
    recommendedEngines,
} from './database-choice';
import { DatabasesSection } from './databases-section';
import { importErrorSubject } from './import-errors';
import type { SentImport } from './import-errors';
import { needsServer } from './no-server-notice';
import { PushesSection } from './pushes-section';
import {
    failureMessage,
    usePredictedAddresses,
    useRepositoryBranches,
    useRepositoryInspection,
} from './queries';
import {
    EMPTY_REPOSITORY,
    appPort,
    applyInspection,
    deployReason,
    formProblem,
    importPayload,
    inspectedApp,
    updateApp,
    variablesContext,
} from './repository-draft';
import { ServerPicture } from './server-picture';
import { repositoryName } from './start-results';
import { useDraftDialogs } from './use-draft-dialogs';

type Repository = App.Data.Git.GitRepositoryData;
type Inspection = App.Data.Projects.RepositoryInspectionData;
type Engine = App.Data.Canvas.DatabaseEngineOptionData;

/** Fields of an app that show their own message, in Build settings. */
const APP_FIELDS = [
    'name',
    'rootDirectory',
    'installCommand',
    'buildCommand',
    'startCommand',
    'port',
];

/**
 * Check and deploy for a repository (docs/08 §13.3). Everything typed here
 * stays in the page until the project is created; another branch or the same
 * repository through a new connection keeps it.
 */
export function RepositoryCheck({
    repository,
    branch,
    onBranchChange,
    onBack,
    engines,
    buildServerOnline,
    readiness,
    room,
    canConnectGit,
}: {
    repository: Repository;
    branch: string;
    onBranchChange: (branch: string) => void;
    onBack: () => void;
    engines: Engine[];
    buildServerOnline: boolean;
    readiness: App.Data.Projects.ServerReadinessData;
    room: App.Data.Templates.ServerRoomData | null;
    canConnectGit: boolean;
}) {
    const [draft, setDraft] = useState(EMPTY_REPOSITORY);
    const [name, setName] = useState(() =>
        slugFrom(repository.fullName.split('/').pop() ?? '', 'project'),
    );
    const [plans, setPlans] = useState<Record<string, Detection>>({});
    const [settings, setSettings] = useState<string[]>([]);
    const [folded, setFolded] = useState<string[] | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // What the positions in the error paths refer to, whatever is picked since.
    const [sent, setSent] = useState<{
        payload: SentImport;
        ids: string[];
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const branches = useRepositoryBranches(repository.id);
    const query = useRepositoryInspection(repository.id, branch);
    const inspection = query.data ?? null;
    const [readFrom, setReadFrom] = useState<Inspection | null>(null);

    if (inspection !== null && inspection !== readFrom) {
        setReadFrom(inspection);
        setDraft((current) => applyInspection(current, inspection, engines));
    }

    const several = draft.apps.length > 1;
    const selected = draft.apps.filter((app) => app.selected);
    const connected = repository.provider !== 'git';
    const canDetect = buildServerOnline;
    const planFor = (id: string) => planOf(plans[id]?.preview);
    // Without a server only the git provider's file list says what is in the code.
    const wasRead =
        canDetect ||
        (inspection?.apps.some((app) => app.runtime !== 'app') ?? false);
    const reading = (id: string) =>
        canDetect && isReading(plans[id] ?? { preview: null, error: null });
    const rowsOf = (id: string) => {
        const app = draft.apps.find((item) => item.id === id);

        return app
            ? draftRows(
                  app.variables,
                  variablesContext(
                      draft,
                      app,
                      inspectedApp(inspection, app),
                      planFor(id),
                      engines,
                  ),
              )
            : [];
    };
    // Several apps start folded, apart from the first.
    const isOpen = (id: string) =>
        folded === null ? id === selected[0]?.id : !folded.includes(id);
    const onOpen = (id: string, open: boolean) =>
        setFolded((current) => {
            const now =
                current ??
                draft.apps.map((app) => app.id).filter((app) => !isOpen(app));

            return open ? now.filter((item) => item !== id) : [...now, id];
        });

    const onDetection = (id: string, detection: Detection) => {
        setPlans((current) => ({ ...current, [id]: detection }));
        const suggested = detection.preview?.suggestions?.databases ?? [];

        if (suggested.length > 0) {
            setDraft((current) => ({
                ...current,
                databases: mergeDatabases(
                    current.databases,
                    suggested,
                    engines,
                    id,
                ),
            }));
        }
    };

    const targets = selected.map((app) => ({
        id: app.id,
        name: app.name || 'App',
        draft: app.variables,
        rows: rowsOf(app.id),
        scopes: selected
            .filter((other) => other.id !== app.id)
            .map((other) => ({
                scope: slugFrom(other.name),
                label: other.name,
                keys: ['PUBLIC_URL'],
            })),
    }));
    const variables = useDraftDialogs(targets, (id, next) =>
        setDraft((current) => updateApp(current, id, { variables: next })),
    );

    // An app whose plan has no port runs without an address.
    const reachable = selected.filter(
        (app) =>
            planFor(app.id) === null || appPort(app, planFor(app.id)) !== null,
    );
    const addresses = usePredictedAddresses(
        name,
        reachable.map((app) => app.name),
    );
    const databases = draft.databases.filter(
        (item) =>
            item.selected &&
            (item.connectTo.length === 0 ||
                item.connectTo.some((id) =>
                    selected.some((app) => app.id === id),
                )),
    );
    const databaseLabels = databases.map(
        (item) =>
            engines.find((engine) => engine.engine === item.engine)?.label ??
            item.engine,
    );
    const warnings = selected.reduce(
        (count, app) => count + (planFor(app.id)?.warnings.length ?? 0),
        0,
    );
    const unsaved = selected.find((app) =>
        laravelWithoutDatabase(
            planFor(app.id)?.framework,
            draft.databases,
            engines,
            app.id,
        ),
    );
    const inspectError = failureMessage(
        query.error,
        'Reading the repository failed. Try again.',
    );

    const errorsOf = (id: string): Record<string, string> => {
        const at = sent?.ids.indexOf(id) ?? -1;

        return at === -1
            ? {}
            : Object.fromEntries(
                  Object.entries(errors).flatMap(([path, message]) => {
                      const field = APP_FIELDS.find(
                          (item) =>
                              path === `apps.${at}.${item}` ||
                              path.startsWith(`apps.${at}.${item}.`),
                      );

                      return field
                          ? [[field, readableError(path, message)]]
                          : [];
                  }),
              );
    };
    const variableErrorsOf = (id: string): Record<string, string> => {
        const at = sent?.ids.indexOf(id) ?? -1;
        const prefix = `apps.${at}.variables.`;

        return Object.fromEntries(
            Object.entries(errors).flatMap(([path, message]) => {
                const key = path.startsWith(prefix)
                    ? sent?.payload.apps[at]?.variables[
                          Number(path.slice(prefix.length).split('.')[0])
                      ]?.key
                    : undefined;

                return key ? [[key, readableError(path, message)]] : [];
            }),
        );
    };
    const shown = [
        'name',
        ...(sent?.ids.flatMap((id, index) => [
            ...(settings.includes(id)
                ? APP_FIELDS.flatMap((field) => [
                      `apps.${index}.${field}`,
                      `apps.${index}.${field}.*`,
                  ])
                : []),
            ...(!several || isOpen(id)
                ? (targets
                      .find((target) => target.id === id)
                      ?.rows.flatMap((row) => {
                          const at =
                              sent.payload.apps[index]?.variables.findIndex(
                                  (item) => item.key === row.key,
                              ) ?? -1;

                          return row.kind === 'value' && at !== -1
                              ? [`apps.${index}.variables.${at}.*`]
                              : [];
                      }) ?? [])
                : []),
        ]) ?? []),
    ];

    const submit = (deploy: boolean) => {
        if (inspection === null) {
            return;
        }

        const payload = importPayload({
            name,
            repository: repository.id,
            branch,
            deploy,
            draft,
            plans: Object.fromEntries(
                Object.entries(plans).map(([id, item]) => [id, item.preview]),
            ),
            engines,
            inspection,
        });
        const ids = selected.map((app) => app.id);

        setBusy(true);
        setErrors({});
        setSent({ payload, ids });
        router.post(store().url, payload, {
            onError: (failed) => {
                setErrors(failed);
                // The message stands at its field, so open what holds it.
                const marked = ids.filter((_, index) =>
                    APP_FIELDS.some((field) =>
                        Object.keys(failed).some((path) =>
                            path.startsWith(`apps.${index}.${field}`),
                        ),
                    ),
                );
                setSettings((current) => [...new Set([...current, ...marked])]);
                marked.forEach((id) => onOpen(id, true));
            },
            onFinish: () => setBusy(false),
        });
    };

    const summary = [
        plural(selected.length, 'app'),
        ...(databases.length > 0 ? [plural(databases.length, 'database')] : []),
    ].join(' and ');
    const list = branches.data ?? [branch];
    const shownName = repositoryName(repository);

    return (
        <CheckLayout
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
            name={name}
            onNameChange={setName}
            nameError={
                errors.name ? readableError('name', errors.name) : undefined
            }
            source={
                <>
                    <span className="min-w-0 [overflow-wrap:anywhere]">
                        {shownName}
                    </span>
                    <Select value={branch} onValueChange={onBranchChange}>
                        <SelectTrigger
                            size="sm"
                            aria-label="Branch"
                            className="h-7 w-auto max-w-56 gap-1.5 px-2 type-mono-small text-foreground"
                        >
                            <GitBranch
                                aria-hidden="true"
                                className="size-3.5"
                            />
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {(list.includes(branch)
                                ? list
                                : [branch, ...list]
                            ).map((item) => (
                                <SelectItem key={item} value={item}>
                                    {item}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {branches.isError && (
                        <span className="type-small text-status-error">
                            {failureMessage(
                                branches.error,
                                'The branches didn’t load.',
                            )}
                        </span>
                    )}
                </>
            }
            change={{ what: 'repository', onClick: onBack }}
            picture={
                <ServerPicture
                    apps={
                        selected.length > 0
                            ? selected.map((app) =>
                                  appLogo(
                                      inspectedApp(inspection, app),
                                      plans[app.id],
                                  ),
                              )
                            : ['app']
                    }
                    databases={databases.map((item) => item.engine)}
                    reachable={selected.length === 0 || reachable.length > 0}
                    reading={
                        selected.length === 0 ||
                        selected.some((app) => reading(app.id))
                    }
                    hasServer={!needsServer(readiness)}
                />
            }
            addresses={
                selected.length > 0 && reachable.length === 0
                    ? null
                    : (addresses.data ?? [null])
            }
            readiness={readiness}
            room={room}
            warning={warnings > 0 ? plural(warnings, 'build warning') : null}
            summary={summary}
            problem={
                inspectError !== null
                    ? 'The repository couldn’t be read'
                    : inspection === null
                      ? 'Waiting for the repository'
                      : formProblem(name, draft)
            }
            reason={deployReason({
                apps: targets.map((target) => ({
                    name: target.name,
                    reading: reading(target.id),
                    rows: target.rows,
                })),
                server: serverReason(readiness),
            })}
            busy={busy}
            onSubmit={submit}
        >
            <Section
                title={several ? 'Apps' : undefined}
                aria-label="Apps"
                actions={
                    several && (
                        <span className="type-small text-muted-foreground">
                            {selected.length} of {draft.apps.length} selected
                        </span>
                    )
                }
            >
                <div className="flex flex-col gap-3">
                    {inspectError !== null ? (
                        <div
                            role="alert"
                            className="flex flex-wrap items-center gap-3 rounded-[14px] border bg-card px-5 py-4 shadow-card"
                        >
                            <StatusIcon state="failed" />
                            <p className="min-w-0 flex-1 basis-60 type-body">
                                {inspectError}
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => void query.refetch()}
                            >
                                Try again
                            </Button>
                        </div>
                    ) : inspection === null ? (
                        <div
                            role="status"
                            className="flex items-center gap-3.5 rounded-[14px] border bg-card px-5 py-[18px] shadow-card"
                        >
                            <span className="flex size-11 shrink-0 items-center justify-center rounded-[11px] border bg-card">
                                <Spinner />
                            </span>
                            <span className="type-heading">
                                Reading the repository
                            </span>
                        </div>
                    ) : draft.apps.length === 0 ? (
                        <p className="rounded-[14px] border bg-card px-5 py-4 type-body shadow-card">
                            No files on this branch yet. Push a commit or choose
                            another branch.
                        </p>
                    ) : (
                        draft.apps.map((app) => {
                            const target = targets.find(
                                (item) => item.id === app.id,
                            );

                            return (
                                <AppCard
                                    key={`${repository.id} ${app.id}`}
                                    repository={repository.id}
                                    branch={branch}
                                    app={app}
                                    inspected={inspectedApp(inspection, app)}
                                    several={several}
                                    open={isOpen(app.id)}
                                    onOpenChange={(open) =>
                                        onOpen(app.id, open)
                                    }
                                    settings={settings.includes(app.id)}
                                    onSettingsChange={(open) =>
                                        setSettings((current) =>
                                            open
                                                ? [...current, app.id]
                                                : current.filter(
                                                      (id) => id !== app.id,
                                                  ),
                                        )
                                    }
                                    onDetection={onDetection}
                                    canDetect={canDetect}
                                    rows={target?.rows ?? []}
                                    onChange={(change) =>
                                        setDraft((current) =>
                                            updateApp(current, app.id, change),
                                        )
                                    }
                                    errors={errorsOf(app.id)}
                                >
                                    {several && target && (
                                        <>
                                            <DraftVariables
                                                id={`variable-${app.id || 'root'}`}
                                                rows={target.rows}
                                                draft={app.variables}
                                                onChange={(next) =>
                                                    setDraft((current) =>
                                                        updateApp(
                                                            current,
                                                            app.id,
                                                            { variables: next },
                                                        ),
                                                    )
                                                }
                                                logos={logosOf(
                                                    inspectedApp(
                                                        inspection,
                                                        app,
                                                    ),
                                                )}
                                                errors={variableErrorsOf(
                                                    app.id,
                                                )}
                                                empty={
                                                    reading(app.id)
                                                        ? 'Looking for variables'
                                                        : wasRead
                                                          ? 'No variables found'
                                                          : 'No variables added'
                                                }
                                                actions={
                                                    <DraftVariableActions
                                                        onPaste={() =>
                                                            variables.paste(
                                                                app.id,
                                                            )
                                                        }
                                                        onAdd={() =>
                                                            variables.add(
                                                                app.id,
                                                            )
                                                        }
                                                    />
                                                }
                                            />
                                            {target.rows.length > 0 && (
                                                <div className="flex justify-end border-t px-4 py-3">
                                                    <DraftVariableActions
                                                        onPaste={() =>
                                                            variables.paste(
                                                                app.id,
                                                            )
                                                        }
                                                        onAdd={() =>
                                                            variables.add(
                                                                app.id,
                                                            )
                                                        }
                                                    />
                                                </div>
                                            )}
                                        </>
                                    )}
                                </AppCard>
                            );
                        })
                    )}
                </div>
            </Section>

            {selected.length > 0 && (
                <>
                    <DatabasesSection
                        engines={engines}
                        databases={draft.databases}
                        onChange={(next) =>
                            setDraft((current) => ({
                                ...current,
                                databases: next,
                            }))
                        }
                        apps={targets}
                        recommended={recommendedEngines(
                            engines,
                            selected.map(
                                (app) => planFor(app.id)?.framework ?? '',
                            ),
                            selected.flatMap(
                                (app) =>
                                    plans[
                                        app.id
                                    ]?.preview?.suggestions?.processes.map(
                                        (process) => process.name,
                                    ) ?? [],
                            ),
                            databases.map((item) => item.engine),
                        )}
                        empty={
                            selected.some((app) => reading(app.id))
                                ? 'No database yet'
                                : wasRead
                                  ? 'No database found'
                                  : 'No database added'
                        }
                        emptyLine={
                            selected.some((app) => reading(app.id))
                                ? 'Reading the code'
                                : wasRead
                                  ? 'None found in the code'
                                  : undefined
                        }
                        warning={
                            unsaved
                                ? `Without a database, ${several ? unsaved.name : 'Laravel'} keeps its data in a file that every deploy resets.`
                                : null
                        }
                    />

                    {!several && targets[0] && (
                        <Section
                            title="Variables"
                            actions={
                                targets[0].rows.length > 0 && (
                                    <DraftVariableActions
                                        onPaste={() => variables.paste()}
                                        onAdd={() => variables.add()}
                                    />
                                )
                            }
                        >
                            <DraftVariables
                                id="variable"
                                className={CARD}
                                rows={targets[0].rows}
                                draft={targets[0].draft}
                                onChange={(next) =>
                                    setDraft((current) =>
                                        updateApp(current, targets[0].id, {
                                            variables: next,
                                        }),
                                    )
                                }
                                logos={logosOf(
                                    inspectedApp(inspection, selected[0]),
                                )}
                                errors={variableErrorsOf(targets[0].id)}
                                empty={
                                    reading(targets[0].id)
                                        ? 'Looking for variables'
                                        : wasRead
                                          ? 'No variables found'
                                          : 'No variables added'
                                }
                                actions={
                                    <DraftVariableActions
                                        onPaste={() => variables.paste()}
                                        onAdd={() => variables.add()}
                                    />
                                }
                            />
                        </Section>
                    )}

                    <PushesSection
                        branch={branch}
                        connected={connected}
                        deployOnPush={draft.deployOnPush}
                        previews={draft.previews}
                        databases={databaseLabels}
                        connectUrl={
                            canConnectGit
                                ? importMethod({ query: { connect: 'github' } })
                                      .url
                                : null
                        }
                        onChange={(change) =>
                            setDraft((current) => ({ ...current, ...change }))
                        }
                    />

                    <BackgroundSection
                        wasRead={wasRead}
                        found={selected.flatMap((app) =>
                            (
                                plans[app.id]?.preview?.suggestions
                                    ?.processes ?? []
                            ).map((process) => ({
                                app: app.id,
                                name: process.name,
                                command: formatArgv(process.command),
                                run: !app.skipped.includes(process.name),
                            })),
                        )}
                        added={draft.processes.filter((process) =>
                            selected.some((app) => app.id === process.app),
                        )}
                        apps={targets.map((target) => ({
                            id: target.id,
                            name: target.name,
                            framework: planFor(target.id)?.framework ?? null,
                        }))}
                        reading={selected.some((app) => reading(app.id))}
                        onToggle={(process, run) =>
                            setDraft((current) => ({
                                ...current,
                                apps: current.apps.map((app) =>
                                    app.id === process.app
                                        ? {
                                              ...app,
                                              skipped: run
                                                  ? app.skipped.filter(
                                                        (item) =>
                                                            item !==
                                                            process.name,
                                                    )
                                                  : [
                                                        ...app.skipped,
                                                        process.name,
                                                    ],
                                          }
                                        : app,
                                ),
                            }))
                        }
                        onAdd={(app, value) =>
                            setDraft((current) => ({
                                ...current,
                                processes: [
                                    ...current.processes,
                                    {
                                        ...value,
                                        app,
                                        id:
                                            Math.max(
                                                0,
                                                ...current.processes.map(
                                                    (item) => item.id,
                                                ),
                                            ) + 1,
                                    },
                                ],
                            }))
                        }
                        onRemove={(id) =>
                            setDraft((current) => ({
                                ...current,
                                processes: current.processes.filter(
                                    (item) => item.id !== id,
                                ),
                            }))
                        }
                    />
                </>
            )}

            <FormErrors
                title="The project wasn’t created"
                errors={errors}
                shown={shown}
                subject={(path) =>
                    importErrorSubject(sent?.payload ?? null, path)
                }
            />
            {variables.dialogs}
        </CheckLayout>
    );
}

/** The marks of outside services by the variables they are read from. */
function logosOf(
    app: App.Data.Projects.InspectedAppData | null,
): Record<string, string> {
    return Object.fromEntries(
        (app?.externals ?? []).flatMap((external) =>
            external.keys.map((key) => [key, external.logo]),
        ),
    );
}
