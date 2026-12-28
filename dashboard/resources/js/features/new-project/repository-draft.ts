import { parseArgv } from '@/lib/argv';
import { listNames } from '@/lib/format';
import { validPort } from '@/lib/port';
import { slugFrom } from '@/lib/slug';
import { scheduleInput } from '@/features/service-settings/schedule-value';
import type { ProcessValue } from '@/features/add-service/process-value';
import {
    EMPTY_DRAFT,
    draftPayload,
    draftRows,
    missingKeys,
} from '@/features/variables/draft';
import type {
    DraftContext,
    DraftRow,
    VariablesDraft,
} from '@/features/variables/draft';
import { grammar } from '@/types/grammar.generated';
import { connectionKeys, mergeDatabases } from './database-choice';
import type { DatabaseChoice } from './database-choice';

type Inspection = App.Data.Projects.RepositoryInspectionData;
type InspectedApp = App.Data.Projects.InspectedAppData;
type Plan = App.Data.Canvas.DetectedPlanData;
type Engine = App.Data.Canvas.DatabaseEngineOptionData;

export type AppDraft = {
    /** The folder it was found in; stays when the folder is changed. */
    id: string;
    folder: string;
    name: string;
    selected: boolean;
    /** null: the detected value is used. */
    install: string | null;
    build: string | null;
    start: string | null;
    port: string | null;
    /** Outside services of its `.env.example` kept as nodes (D162). */
    externals: string[];
    variables: VariablesDraft;
    /** Workers the code suggests that are left out. */
    skipped: string[];
};

export type ProcessDraft = ProcessValue & { id: number; app: string };

/** Everything typed on the Check and deploy page of a repository. */
export type RepositoryDraft = {
    apps: AppDraft[];
    databases: DatabaseChoice[];
    processes: ProcessDraft[];
    deployOnPush: boolean;
    previews: boolean;
};

export const EMPTY_REPOSITORY: RepositoryDraft = {
    apps: [],
    databases: [],
    processes: [],
    deployOnPush: true,
    previews: false,
};

function appDraft(app: InspectedApp, single: boolean): AppDraft {
    return {
        id: app.rootDirectory,
        folder: app.rootDirectory,
        name: single ? 'web' : slugFrom(app.name, 'app'),
        selected: app.selected,
        install: null,
        build: null,
        start: null,
        port: null,
        externals: app.externals.map((external) => external.preset),
        variables: EMPTY_DRAFT,
        skipped: [],
    };
}

/**
 * The page after reading a branch. Apps that are still there keep what was
 * typed, so switching the branch or connecting GitHub loses nothing.
 */
export function applyInspection(
    draft: RepositoryDraft,
    inspection: Inspection,
    engines: Engine[],
): RepositoryDraft {
    const single = inspection.apps.length === 1;
    const apps = inspection.apps.map(
        (app) =>
            draft.apps.find((item) => item.id === app.rootDirectory) ??
            appDraft(app, single),
    );
    const ids = apps.map((app) => app.id);

    return {
        ...draft,
        apps,
        databases: inspection.databases.reduce(
            (databases, suggested) =>
                suggested.apps.reduce(
                    (current, app) =>
                        mergeDatabases(current, [suggested], engines, app),
                    databases,
                ),
            draft.databases,
        ),
        processes: draft.processes.filter((item) => ids.includes(item.app)),
    };
}

export function updateApp(
    draft: RepositoryDraft,
    id: string,
    change: Partial<AppDraft>,
): RepositoryDraft {
    return {
        ...draft,
        apps: draft.apps.map((app) =>
            app.id === id ? { ...app, ...change } : app,
        ),
    };
}

/** `PUBLIC_API_URL` names the app `api`: the key of its address, or null. */
function addressedApp(key: string, apps: AppDraft[]): AppDraft | null {
    const name =
        /^(?:NEXT_PUBLIC_|NUXT_PUBLIC_|EXPO_PUBLIC_|PUBLIC_|VITE_|REACT_APP_)?([A-Z0-9_]+?)_(?:BASE_)?URL$/.exec(
            key,
        )?.[1];

    return name === undefined
        ? null
        : (apps.find(
              (app) => app.name.toUpperCase().replaceAll('-', '_') === name,
          ) ?? null);
}

/** What is known about an app's variables, from its files, its plan and the databases picked. */
export function variablesContext(
    draft: RepositoryDraft,
    app: AppDraft,
    inspected: InspectedApp | null,
    plan: Plan | null,
    engines: Engine[],
): DraftContext {
    const aliases = (plan?.envAliases ?? []).map(
        (alias) => alias.split(' ')[0],
    );
    const example = inspected?.envKeys ?? [];
    // `.env.example` is the list the author keeps; the code's references are the next best.
    const found = (
        example.length > 0 ? example : (plan?.envReferences ?? [])
    ).filter((key) => !aliases.includes(key));
    const others = draft.apps.filter(
        (item) => item.selected && item.id !== app.id,
    );

    return {
        found,
        required: plan?.requiredSecrets ?? [],
        generated: plan?.generatedSecrets ?? [],
        databases: draft.databases.flatMap((choice) => {
            const engine = engines.find(
                (item) => item.engine === choice.engine,
            );

            return engine &&
                choice.selected &&
                choice.connectTo.includes(app.id)
                ? [
                      {
                          engine: choice.engine,
                          label: engine.label,
                          keys: connectionKeys(engine, plan?.framework),
                      },
                  ]
                : [];
        }),
        addresses: Object.fromEntries(
            found.flatMap((key) => {
                const other = addressedApp(key, others);

                return other
                    ? [
                          [
                              key,
                              {
                                  service: other.name,
                                  value: `\${{${slugFrom(other.name)}.PUBLIC_URL}}`,
                              },
                          ],
                      ]
                    : [];
            }),
        ),
    };
}

/** The port an app deploys with: the one typed over the detection, else the detected one. */
export function appPort(app: AppDraft, plan: Plan | null): number | null {
    return app.port !== null ? validPort(app.port) : (plan?.port ?? null);
}

/** Why a folder can't be used, or null. */
export function folderProblem(folder: string): string | null {
    return folder === '' ||
        (grammar.relPath.test(folder) &&
            !folder.split('/').some((part) => part === '.' || part === '..'))
        ? null
        : 'Enter a folder of the repository, such as apps/web.';
}

/** Commands and folder as typed: leading and trailing slashes don't matter. */
export function cleanFolder(folder: string): string {
    return folder.trim().replace(/^(\.?\/)+|\/+$/g, '');
}

/**
 * What the form can't be sent with. Different from what blocks a deploy
 * ({@link deployReason}): a project can be created before those are solved.
 */
export function formProblem(
    name: string,
    draft: RepositoryDraft,
): string | null {
    const apps = draft.apps.filter((app) => app.selected);

    if (name.trim() === '') {
        return 'Give the project a name.';
    }

    if (apps.length === 0) {
        return 'Select at least one app.';
    }

    for (const app of apps) {
        const subject = apps.length > 1 ? `${app.name || 'An app'}: ` : '';

        if (app.name.trim() === '') {
            return 'Give the service a name.';
        }

        if (app.port !== null && validPort(app.port) === null) {
            return `${subject}Enter a port from 1 to 65535.`;
        }

        if (app.start !== null && parseArgv(app.start) === null) {
            return `${subject}A quote in the start command is not closed.`;
        }

        if (folderProblem(app.folder) !== null) {
            return `${subject}Check the folder.`;
        }
    }

    return null;
}

/** What still keeps the first deploy from working. */
export function deployReason({
    apps,
    server,
}: {
    /** The selected apps, with their rows and whether detection has finished. */
    apps: { name: string; reading: boolean; rows: DraftRow[] }[];
    /** Why there is no server to deploy to. */
    server: string | null;
}): string | null {
    if (apps.length === 0 || apps.some((app) => app.reading)) {
        return 'Waiting for the build settings';
    }

    const missing = apps
        .map((app) => ({ name: app.name, keys: missingKeys(app.rows) }))
        .find((app) => app.keys.length > 0);

    if (missing) {
        return apps.length > 1
            ? `${missing.name} needs ${listNames(missing.keys)}`
            : `Needs ${listNames(missing.keys)}`;
    }

    return server;
}

/** The request that creates the project. */
export function importPayload({
    name,
    repository,
    branch,
    deploy,
    draft,
    plans,
    engines,
    inspection,
}: {
    name: string;
    repository: string;
    branch: string;
    deploy: boolean;
    draft: RepositoryDraft;
    plans: Record<string, App.Data.Canvas.PlanPreviewData | null>;
    engines: Engine[];
    inspection: Inspection;
}) {
    const apps = draft.apps.filter((app) => app.selected);
    const command = (value: string | null) =>
        value === null || value.trim() === '' ? null : value.trim();

    return {
        name: name.trim(),
        repository,
        branch,
        deploy,
        deployOnPush: draft.deployOnPush,
        previews: draft.previews,
        apps: apps.map((app) => {
            const preview = plans[app.id] ?? null;
            const plan = preview?.plan ?? null;
            const inspected = inspectedApp(inspection, app);
            const start = command(app.start);

            return {
                name: app.name.trim(),
                rootDirectory: app.folder || null,
                port: appPort(app, plan),
                framework: plan?.framework ?? null,
                installCommand: command(app.install),
                buildCommand: command(app.build),
                startCommand: start === null ? null : parseArgv(start),
                externals: inspected ? app.externals : [],
                variables: draftPayload(
                    draftRows(
                        app.variables,
                        variablesContext(draft, app, inspected, plan, engines),
                    ),
                ),
                processes: [
                    ...(preview?.suggestions?.processes ?? [])
                        .filter((item) => !app.skipped.includes(item.name))
                        .map((item) => ({
                            name: item.name,
                            command: item.command,
                            kind: 'worker' as const,
                            schedule: null,
                        })),
                    ...draft.processes
                        .filter((item) => item.app === app.id)
                        .map((item) => ({
                            name: item.name.trim(),
                            command: parseArgv(item.command) ?? [],
                            kind: item.kind,
                            schedule:
                                item.kind === 'cron'
                                    ? scheduleInput(item.schedule)
                                    : null,
                        })),
                ],
            };
        }),
        databases: draft.databases
            .filter((item) => item.selected)
            .map((item) => ({
                engine: item.engine,
                name: item.engine,
                connectTo: apps
                    .filter((app) => item.connectTo.includes(app.id))
                    .map((app) => app.folder),
            })),
    };
}

/** What the file list says about the app's folder; null for a folder typed here. */
export function inspectedApp(
    inspection: Inspection | null,
    app: AppDraft,
): InspectedApp | null {
    return (
        inspection?.apps.find((item) => item.rootDirectory === app.folder) ??
        null
    );
}
