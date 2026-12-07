import { plural } from '@/lib/format';
import { labelOf, vocabulary } from '@/lib/vocabulary';

export type SourceProject = App.Data.Imports.Pages.ImportSourceProjectData;
export type SourceItem = App.Data.Imports.Pages.ImportSourceItemData;

export type ItemCounts = {
    apps: number;
    databases: number;
    domains: number;
    crons: number;
};

const ENGINE_LOGO: Partial<
    Record<App.Enums.Imports.SourceDatabaseEngine, string>
> = {
    keydb: 'valkey',
    dragonfly: 'valkey',
    libsql: 'app',
    sqlite: 'app',
};

const KIND_LOGO: Record<string, string> = {
    cron: 'cron',
    worker: 'worker',
    static: 'static',
    image: 'docker',
    compose: 'docker',
    template: 'app',
};

const KIND_WORD: Record<string, string> = {
    app: 'App',
    static: 'Static site',
    worker: 'Worker',
    cron: 'Cron job',
    image: 'Image',
    compose: 'Compose stack',
    template: 'Backend',
};

/** `Logo` key for a source item. */
export function itemLogo(item: SourceItem): string {
    if (item.engine) {
        return ENGINE_LOGO[item.engine] ?? item.engine;
    }

    return item.template ?? KIND_LOGO[item.kind] ?? 'app';
}

/** "PostgreSQL", "Worker, 12 variables", "App, 8 variables, 2 domains". */
export function itemSubtitle(item: SourceItem): string {
    if (item.engine) {
        return (
            labelOf(vocabulary.Imports.SourceDatabaseEngine, item.engine) ??
            item.engine
        );
    }

    const parts = [KIND_WORD[item.kind] ?? 'App'];

    if (item.variables > 0) {
        parts.push(plural(item.variables, 'variable'));
    }

    if (item.domains > 0) {
        parts.push(plural(item.domains, 'domain'));
    }

    return parts.join(', ');
}

export function countsOf(items: SourceItem[]): ItemCounts {
    return items.reduce<ItemCounts>(
        (sum, item) => ({
            apps:
                sum.apps +
                (item.kind === 'database' || item.kind === 'cron' ? 0 : 1),
            databases: sum.databases + (item.kind === 'database' ? 1 : 0),
            domains: sum.domains + item.domains,
            crons: sum.crons + (item.kind === 'cron' ? 1 : 0),
        }),
        { apps: 0, databases: 0, domains: 0, crons: 0 },
    );
}
