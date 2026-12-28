type Engine = App.Data.Canvas.DatabaseEngineOptionData;
type Suggested = App.Data.Projects.SuggestedDatabaseData;

/** A database to create with the project. */
export type DatabaseChoice = {
    engine: App.Enums.DatabaseEngine;
    /** Why it was suggested (`.env.example`, the code); null when added here. */
    reason: string | null;
    /** Ids of the apps it connects to. */
    connectTo: string[];
    selected: boolean;
};

/** Kinds of database an app keeps its data in. */
const PRIMARY_CATEGORIES: Engine['category'][] = ['relational', 'document'];
/** Frameworks whose usual setup is a Postgres database. */
const POSTGRES_FIRST = /laravel|rails|django|phoenix|adonis/i;
/** Processes that point at a queue (a Redis-backed worker). */
const QUEUE = /queue|worker|horizon|sidekiq|celery|bull/i;

function categoryOf(
    engines: Engine[],
    engine: string,
): Engine['category'] | null {
    return engines.find((item) => item.engine === engine)?.category ?? null;
}

/**
 * Databases the code asks for, joined into the ones on the page: one per
 * engine, connected to every app that needs it. A fallback (Postgres for a
 * Laravel app on SQLite) joins only when nothing of its kind is connected
 * to the app yet, picked or switched off.
 */
export function mergeDatabases(
    current: DatabaseChoice[],
    suggested: Suggested[],
    engines: Engine[],
    app: string,
): DatabaseChoice[] {
    let next = current;

    for (const { engine, reason, fallback } of suggested) {
        const category = categoryOf(engines, engine);

        if (
            fallback &&
            next.some(
                (item) =>
                    item.connectTo.includes(app) &&
                    categoryOf(engines, item.engine) === category,
            )
        ) {
            continue;
        }

        const existing = next.find((item) => item.engine === engine);

        if (!existing) {
            next = [
                ...next,
                { engine, reason, connectTo: [app], selected: true },
            ];
        } else if (!existing.connectTo.includes(app)) {
            next = next.map((item) =>
                item === existing
                    ? { ...item, connectTo: [...item.connectTo, app] }
                    : item,
            );
        }
    }

    return next;
}

/** Whether a Laravel app is left without a database it keeps data in. */
export function laravelWithoutDatabase(
    framework: string | null | undefined,
    databases: DatabaseChoice[],
    engines: Engine[],
    app: string,
): boolean {
    return (
        framework === 'Laravel' &&
        !databases.some((item) => {
            const category = categoryOf(engines, item.engine);

            return (
                item.selected &&
                item.connectTo.includes(app) &&
                category !== null &&
                PRIMARY_CATEGORIES.includes(category)
            );
        })
    );
}

/**
 * The engines that fit what was detected: the first relational one for the
 * usual web frameworks, the first key-value one with a queue worker. Never
 * one of a kind that is there already.
 */
export function recommendedEngines(
    engines: Engine[],
    frameworks: string[],
    processes: string[],
    taken: string[],
): string[] {
    const kinds = taken.map((engine) => categoryOf(engines, engine));
    const first = (category: Engine['category']) =>
        kinds.includes(category)
            ? []
            : engines
                  .filter((item) => item.category === category)
                  .slice(0, 1)
                  .map((item) => item.engine);

    return [
        ...(frameworks.some((name) => POSTGRES_FIRST.test(name))
            ? first('relational')
            : []),
        ...(processes.some((name) => QUEUE.test(name))
            ? first('key_value')
            : []),
    ];
}

/** The variables a connection to the engine sets in an app of this framework. */
export function connectionKeys(
    engine: Engine,
    framework: string | null | undefined,
): string[] {
    const style = framework === 'Laravel' ? 'laravel' : 'url';

    return engine.connectionKeys[style] ?? engine.connectionKeys.url ?? [];
}
