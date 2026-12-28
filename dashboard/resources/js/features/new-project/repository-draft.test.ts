import { expect, test } from 'vite-plus/test';
import { newProcess } from '@/features/add-service/process-value';
import { setDraftValue } from '@/features/variables/draft';
import {
    EMPTY_REPOSITORY,
    applyInspection,
    cleanFolder,
    deployReason,
    folderProblem,
    formProblem,
    importPayload,
    updateApp,
    variablesContext,
} from './repository-draft';

const engines = [
    {
        engine: 'postgres',
        label: 'PostgreSQL',
        category: 'relational',
        connectionKeys: { url: ['DATABASE_URL'], laravel: ['DB_HOST'] },
    },
    {
        engine: 'mysql',
        label: 'MySQL',
        category: 'relational',
        connectionKeys: { url: ['DATABASE_URL'] },
    },
] as unknown as App.Data.Canvas.DatabaseEngineOptionData[];
const app = (rootDirectory: string, envKeys: string[] = []) => ({
    rootDirectory,
    name: rootDirectory.split('/').pop() || 'shop',
    runtime: 'node',
    selected: rootDirectory !== 'apps/docs',
    envExample: null,
    envKeys,
    externals: [],
});
const inspection = (
    ...apps: ReturnType<typeof app>[]
): App.Data.Projects.RepositoryInspectionData => ({
    repository: 'repo',
    branch: 'main',
    apps,
    databases: [
        {
            engine: 'postgres',
            reason: 'DATABASE_URL in .env.example',
            apps: [apps[0].rootDirectory],
            fallback: false,
        },
    ],
    complete: true,
});
const plan = (values: Partial<App.Data.Canvas.DetectedPlanData>) =>
    ({
        framework: 'SvelteKit',
        port: 3000,
        envAliases: [],
        envReferences: [],
        requiredSecrets: [],
        generatedSecrets: [],
        ...values,
    }) as unknown as App.Data.Canvas.DetectedPlanData;
const preview = (value: App.Data.Canvas.DetectedPlanData) =>
    ({
        status: 'ready',
        plan: value,
        suggestions: {
            processes: [{ name: 'queue', command: ['node', 'queue.js'] }],
            databases: [],
        },
    }) as unknown as App.Data.Canvas.PlanPreviewData;

test('a single app is called web, several keep their folder names', () => {
    const names = (...apps: ReturnType<typeof app>[]) =>
        applyInspection(
            EMPTY_REPOSITORY,
            inspection(...apps),
            engines,
        ).apps.map((item) => item.name);

    expect(names(app(''))).toEqual(['web']);
    expect(names(app('apps/shop'), app('apps/api'))).toEqual(['shop', 'api']);
});

test('reading another branch keeps what was typed', () => {
    const first = inspection(app('', ['DATABASE_URL']));
    let draft = applyInspection(EMPTY_REPOSITORY, first, engines);
    draft = updateApp(draft, '', {
        name: 'site',
        variables: setDraftValue(draft.apps[0].variables, 'A', {
            value: '1',
            secret: false,
        }),
    });
    draft = {
        ...draft,
        databases: [{ ...draft.databases[0], selected: false }],
    };

    const next = applyInspection(draft, { ...first, branch: 'dev' }, engines);

    expect(next.apps).toEqual(draft.apps);
    expect(next.databases).toEqual(draft.databases);
});

test('the request holds the commands, processes and only the values the app needs', () => {
    const read = inspection(app('', ['DATABASE_URL', 'NAME']));
    let draft = applyInspection(EMPTY_REPOSITORY, read, engines);
    draft = updateApp(draft, '', {
        start: "node 'my server.js'",
        build: ' ',
        port: '8080',
        folder: 'apps/web',
        variables: setDraftValue(
            setDraftValue(draft.apps[0].variables, 'NAME', {
                value: 'Shop',
                secret: false,
            }),
            'DATABASE_URL',
            { value: 'postgres://localhost/x', secret: false },
        ),
    });
    draft = {
        ...draft,
        processes: [
            {
                ...newProcess('cron'),
                command: 'node nightly.js',
                schedule: '0 3 * * *',
                id: 1,
                app: '',
            },
        ],
    };
    const payload = importPayload({
        name: ' Shop ',
        repository: 'repo',
        branch: 'main',
        deploy: true,
        draft,
        plans: { '': preview(plan({})) },
        engines,
        inspection: read,
    });

    expect(payload).toMatchObject({
        name: 'Shop',
        deployOnPush: true,
        previews: false,
        databases: [
            { engine: 'postgres', name: 'postgres', connectTo: ['apps/web'] },
        ],
    });
    expect(payload.apps).toHaveLength(1);
    expect(payload.apps[0]).toMatchObject({
        name: 'web',
        rootDirectory: 'apps/web',
        port: 8080,
        startCommand: ['node', 'my server.js'],
        buildCommand: null,
        installCommand: null,
        variables: [{ key: 'NAME', value: 'Shop', secret: false }],
    });
    expect(payload.apps[0].processes).toMatchObject([
        { name: 'queue', kind: 'worker', schedule: null },
        {
            name: 'scheduler',
            kind: 'cron',
            command: ['node', 'nightly.js'],
            schedule: { cron: '0 3 * * *' },
        },
    ]);
});

test('a key that names another app gets its address', () => {
    const read = inspection(
        app('apps/web', ['PUBLIC_API_URL']),
        app('apps/api'),
    );
    const draft = applyInspection(EMPTY_REPOSITORY, read, engines);

    expect(
        variablesContext(draft, draft.apps[0], read.apps[0], null, engines)
            .addresses,
    ).toEqual({
        PUBLIC_API_URL: { service: 'api', value: '${{api.PUBLIC_URL}}' },
    });

    const without = updateApp(draft, 'apps/api', { selected: false });
    expect(
        variablesContext(without, without.apps[0], read.apps[0], null, engines)
            .addresses,
    ).toEqual({});
});

test('the code’s references stand in for a missing .env.example', () => {
    const read = inspection(app(''));
    const draft = applyInspection(EMPTY_REPOSITORY, read, engines);

    expect(
        variablesContext(
            draft,
            draft.apps[0],
            read.apps[0],
            plan({
                envReferences: ['APP_URL', 'STRIPE_KEY'],
                envAliases: ['APP_URL from PUBLIC_URL'],
            }),
            engines,
        ).found,
    ).toEqual(['STRIPE_KEY']);
});

test('a deploy waits for detection, required variables and a server', () => {
    const missing = {
        kind: 'value' as const,
        key: 'JWT_PRIVATE_KEY',
        value: '',
        secret: true,
        required: true,
        reason: null,
        added: false,
        replaces: null,
    };
    const web = { name: 'web', reading: false, rows: [] };
    const api = { name: 'api', reading: false, rows: [missing] };
    const server = 'Needs a server';

    expect(deployReason({ apps: [{ ...web, reading: true }], server })).toBe(
        'Waiting for the build settings',
    );
    expect(deployReason({ apps: [web, api], server })).toBe(
        'api needs JWT_PRIVATE_KEY',
    );
    expect(deployReason({ apps: [api], server })).toBe('Needs JWT_PRIVATE_KEY');
    expect(deployReason({ apps: [web], server })).toBe('Needs a server');
    expect(deployReason({ apps: [web], server: null })).toBeNull();
});

test('a form without a name, an app or a usable port says so', () => {
    const draft = applyInspection(
        EMPTY_REPOSITORY,
        inspection(app('')),
        engines,
    );

    expect(formProblem('shop', draft)).toBeNull();
    expect(formProblem(' ', draft)).toBe('Give the project a name.');
    expect(formProblem('shop', updateApp(draft, '', { selected: false }))).toBe(
        'Select at least one app.',
    );
    expect(formProblem('shop', updateApp(draft, '', { port: '0' }))).toBe(
        'Enter a port from 1 to 65535.',
    );
    expect(formProblem('shop', updateApp(draft, '', { start: "a 'b" }))).toBe(
        'A quote in the start command is not closed.',
    );
});

test('folders are read the way people type them', () => {
    expect(cleanFolder(' ./apps/web/ ')).toBe('apps/web');
    expect(cleanFolder('/')).toBe('');
    expect(folderProblem('apps/web')).toBeNull();
    expect(folderProblem('../secret')).not.toBeNull();
});
