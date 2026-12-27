/**
 * Sample data for the imports gallery (D134): a Dokploy account with a
 * central Postgres used by two projects, a Compose stack and a cron. The
 * shapes are the generated page Data; nothing here is wired to a server.
 */

type Option = App.Data.Imports.Pages.ImportSourceOptionData;
type Item = App.Data.Imports.Pages.ImportRunItemData;
type Question = App.Data.Imports.NeedsYouQuestion;

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

export const at = minutesAgo;

/** SkipImportItem::DATABASE_WARNING, as the server sends it. */
const SKIP_DATABASE_WARNING =
    'Its apps then start with an empty database. You can import the data later on the database’s Data tab.';

const option = (
    patch: Partial<Option> & Pick<Option, 'kind' | 'label'>,
): Option => ({
    group: 'hosted',
    available: false,
    summary: '',
    needsBaseUrl: false,
    baseUrlPlaceholder: null,
    tokenLabel: 'API token',
    tokenWhere: 'Settings → API',
    scopes: [],
    readOnly: `launchroom only reads from ${patch.label}. Nothing there is changed.`,
    prerequisite: null,
    tokenNote: null,
    tokenCommand: null,
    scopeLabel: null,
    scopeHint: null,
    scopePlaceholder: null,
    docs: `migrate/from-another-platform#${patch.kind}`,
    codeLabel: null,
    codeHint: null,
    ...patch,
});

export const OPTIONS: Option[] = [
    option({
        kind: 'dokploy',
        label: 'Dokploy',
        group: 'panel',
        available: true,
        summary: 'Apps, Compose stacks, databases and domains',
        needsBaseUrl: true,
        baseUrlPlaceholder: 'https://dokploy.example.com',
        tokenLabel: 'API key',
        tokenWhere: 'Settings → Profile → API keys',
        scopes: [
            'Read projects, apps and their domains',
            'Read variables, sealed the moment they arrive',
            'Read database logins to copy your data',
            'Read the backup destination to use a backup instead',
        ],
    }),
    option({
        kind: 'coolify',
        label: 'Coolify',
        group: 'panel',
        available: true,
        summary: 'Apps, services, databases and domains',
        needsBaseUrl: true,
        baseUrlPlaceholder: 'https://coolify.example.com',
        tokenLabel: 'API token',
        tokenWhere: 'Keys & Tokens → API tokens',
        scopes: [
            'Read projects and apps (permission read)',
            'Read variables and logins (permission read:sensitive)',
        ],
    }),
    option({
        kind: 'railway',
        label: 'Railway',
        group: 'hosted',
        available: true,
        summary: 'Services, databases, variables and domains',
        tokenLabel: 'Account token',
        tokenWhere: 'Account settings → Tokens',
        scopes: [
            'Read projects, services and cron schedules',
            'Read variables, references stay references',
            'Read database logins to copy your data',
        ],
    }),
    option({
        kind: 'heroku',
        label: 'Heroku',
        available: true,
        summary:
            'Pipelines and apps with their process types, Postgres with its data, config vars and domains.',
        tokenLabel: 'Authorization token',
        tokenWhere:
            'Account Settings → Applications → Authorizations → Create authorization',
        scopes: [
            'Read apps, pipelines, formation and add-ons',
            'Read config vars and their values (read-protected)',
            'Read domains and builds',
        ],
        tokenNote:
            'Give it the read-protected scope. With read, Heroku hides config vars.',
        tokenCommand:
            'heroku authorizations:create --scope read-protected --description launchroom',
        scopeLabel: 'Team',
        scopeHint:
            'A Heroku team’s name, to import only its apps. Leave it empty for every app the token reaches.',
        scopePlaceholder: 'acme',
    }),
    option({
        kind: 'vercel',
        label: 'Vercel',
        available: true,
        summary:
            'Projects with their framework, variables, domains and cron jobs, and Marketplace databases with their data.',
        tokenLabel: 'Access token',
        tokenWhere: 'Account Settings → Tokens → Create Token',
        scopes: [
            'Read projects and their latest production deployment',
            'Read environment variables (Sensitive values stay hidden)',
            'Read domains and DNS records on Vercel',
            'Read the connection strings of Marketplace databases',
        ],
        tokenNote: 'Set its scope to your account or one team, not a project.',
        scopeLabel: 'Team',
        scopeHint:
            'The team’s slug from its address, vercel.com/<slug>. Leave it empty for every team the token reaches.',
        scopePlaceholder: 'acme',
    }),
    option({
        kind: 'netlify',
        label: 'Netlify',
        available: true,
        summary:
            'Sites with their framework, variables by deploy context, domains, redirects and Netlify Database.',
        tokenLabel: 'Personal access token',
        tokenWhere:
            'User settings → Applications → Personal access tokens → New access token',
        scopes: [
            'Read sites, deploys and build settings',
            'Read environment variables (secret values stay hidden)',
            'Read domains and DNS records on Netlify',
        ],
        scopeLabel: 'Team',
        scopePlaceholder: 'acme',
    }),
    option({
        kind: 'render',
        label: 'Render',
        available: true,
        summary:
            'Services, workers, cron jobs, static sites, environment groups, Postgres with its data and Key Value.',
        tokenLabel: 'API key',
        tokenWhere: 'Account Settings → API Keys → Create API Key',
        scopes: [
            'Read workspaces, projects and services',
            'Read environment variables, groups and secret files',
            'Read Postgres connection details for the copy',
        ],
        tokenNote:
            'A read-only key is enough: pick Read only when Render offers it.',
        scopeLabel: 'Workspace',
        scopePlaceholder: 'tea-…',
    }),
    option({
        kind: 'fly',
        label: 'Fly.io',
        available: true,
        summary:
            'Apps and their process groups, scheduled Machines, environment values, volumes, certificates, and Fly Postgres or Managed Postgres with their data.',
        tokenLabel: 'Read-only token',
        tokenWhere:
            'Run fly tokens create readonly in a terminal, or Dashboard → Tokens',
        scopes: [
            'Read apps and their Machines in one organization',
            'Read environment values (secrets stay hidden: only their names)',
            'Read volumes and certificates',
        ],
        tokenCommand: 'fly tokens create readonly',
        scopeLabel: 'Organization',
        scopePlaceholder: 'acme',
    }),
    option({
        kind: 'caprover',
        label: 'CapRover',
        group: 'panel',
        available: true,
        needsBaseUrl: true,
        baseUrlPlaceholder: 'https://caprover.example.com',
        summary:
            'Apps, one-click databases with their data, variables, volumes, custom domains and instance counts.',
        tokenLabel: 'Dashboard password',
        tokenWhere: 'The password you sign in to the CapRover dashboard with',
        scopes: [
            'Sign in once and keep only CapRover’s session, never the password',
            'Read projects and app definitions: variables, volumes, port mappings, domains',
        ],
        tokenNote:
            'CapRover has no API keys. launchroom signs in once with the password and keeps only the session CapRover hands back, which expires after 20 days.',
        codeLabel: 'Two-factor code',
        codeHint:
            'Only when two-factor authentication is on in CapRover. Used for the one sign-in, never stored.',
    }),
    option({
        kind: 'portainer',
        label: 'Portainer',
        group: 'panel',
        available: true,
        needsBaseUrl: true,
        baseUrlPlaceholder: 'https://portainer.example.com',
        summary:
            'Stacks through the Compose import, standalone containers, databases with their data and domains from proxy labels.',
        tokenLabel: 'Access token',
        tokenWhere: 'My account → Access tokens → Add access token',
        scopes: [
            'Read environments and stacks with their Compose files and variables',
            'List and inspect containers and images through Portainer (read only)',
            'Read domains from Traefik, Caddy or nginx-proxy labels',
        ],
    }),
    option({ kind: 'docker_host', label: 'A Docker host', group: 'docker' }),
];

export const DOKPLOY = OPTIONS[0];
export const COOLIFY = OPTIONS[1];
export const RAILWAY = OPTIONS[2];
export const HEROKU = OPTIONS[3];
export const VERCEL = OPTIONS[4];
export const CAPROVER =
    OPTIONS.find((entry) => entry.kind === 'caprover') ?? OPTIONS[0];

const source: App.Data.Imports.Pages.ImportSourceData = {
    id: 'isr_01JDEMO',
    kind: 'dokploy',
    label: 'Dokploy',
    account: 'ana@acme.dev',
    baseUrl: 'https://dokploy.acme.dev',
    keep: false,
    connected: true,
    allowPrivateNetwork: false,
    verifiedAt: minutesAgo(3),
    lastError: null,
};

export const RUN: App.Data.Imports.Pages.ImportRunHeaderData = {
    id: 'irn_01JDEMO',
    status: 'running',
    sourceKind: 'dokploy',
    sourceLabel: 'Dokploy',
    account: 'ana@acme.dev',
    source,
    canUpdate: true,
    canCancel: true,
    createdAt: minutesAgo(20),
    startedAt: minutesAgo(12),
    finishedAt: null,
    error: null,
};

const sourceItem = (
    patch: Partial<App.Data.Imports.Pages.ImportSourceItemData> &
        Pick<
            App.Data.Imports.Pages.ImportSourceItemData,
            'ref' | 'name' | 'kind'
        >,
): App.Data.Imports.Pages.ImportSourceItemData => ({
    engine: null,
    status: 'ready',
    reason: null,
    project: 'p:shop',
    variables: 0,
    unknownValues: 0,
    domains: 0,
    template: null,
    ...patch,
});

const production = (ref: string) => ({
    ref: `${ref}:prod`,
    name: 'production',
    production: true,
    persistent: true,
    preview: false,
});

export const SOURCE_PROJECTS: App.Data.Imports.Pages.ImportSourceProjectData[] =
    [
        {
            ref: 'shop',
            name: 'shop',
            chosen: true,
            environments: [
                production('shop'),
                {
                    ref: 'shop:staging',
                    name: 'staging',
                    production: false,
                    persistent: true,
                    preview: false,
                },
            ],
            items: [
                sourceItem({
                    ref: 'web',
                    name: 'web',
                    kind: 'app',
                    variables: 14,
                    domains: 2,
                }),
                sourceItem({
                    ref: 'worker',
                    name: 'worker',
                    kind: 'worker',
                    variables: 9,
                }),
                sourceItem({
                    ref: 'nightly',
                    name: 'nightly-report',
                    kind: 'cron',
                    status: 'needs_you',
                    variables: 3,
                }),
                sourceItem({
                    ref: 'pg',
                    name: 'postgres-main',
                    kind: 'database',
                    engine: 'postgres',
                }),
            ],
        },
        {
            ref: 'blog',
            name: 'blog',
            chosen: true,
            environments: [production('blog')],
            items: [
                sourceItem({
                    ref: 'ghost',
                    name: 'ghost',
                    kind: 'app',
                    project: 'p:shop',
                    variables: 6,
                    unknownValues: 1,
                    domains: 1,
                }),
            ],
        },
        {
            ref: 'tools',
            name: 'internal-tools',
            chosen: true,
            environments: [production('tools')],
            items: [
                sourceItem({
                    ref: 'stack',
                    name: 'metabase',
                    kind: 'compose',
                    project: 'p:tools',
                    variables: 4,
                }),
                sourceItem({
                    ref: 'edge',
                    name: 'edge-functions',
                    kind: 'app',
                    status: 'cant_import',
                    reason: 'Runs only as serverless functions, which launchroom doesn’t run.',
                    project: null,
                }),
                sourceItem({
                    ref: 'cache',
                    name: 'redis',
                    kind: 'database',
                    engine: 'redis',
                    project: 'p:tools',
                }),
            ],
        },
        {
            ref: 'legacy',
            name: 'landing',
            chosen: false,
            environments: [production('legacy')],
            items: [
                sourceItem({
                    ref: 'landing',
                    name: 'landing',
                    kind: 'static',
                    status: 'already_imported',
                    project: null,
                    domains: 1,
                }),
            ],
        },
    ];

export const COUNTS: App.Data.Imports.Pages.ImportCountsData = {
    projects: 4,
    apps: 6,
    databases: 2,
    domains: 4,
    environments: 5,
};

const server = (
    id: string,
    name: string,
    freeMemoryMb: number,
    freeDiskMb: number,
    publicIp: string,
) => ({
    id,
    name,
    freeMemoryMb,
    freeDiskMb,
    platform: 'linux/amd64',
    publicIp,
    importRelay: false,
    foreignVolumeCopy: false,
});

export const SERVERS = [
    server('srv_1', 'fra-1', 5800, 118_000, '203.0.113.7'),
    server('srv_2', 'home-nuc', 2100, 410_000, '198.51.100.24'),
];

const question = (
    patch: Partial<Question> & Pick<Question, 'id' | 'type' | 'title'>,
): Question => ({
    wait: 'start',
    subject: '',
    choices: [],
    project: 'p:shop',
    detail: null,
    answer: null,
    variable: null,
    service: null,
    suggestion: null,
    servers: [],
    unlock: null,
    registry: null,
    mountPath: null,
    volume: null,
    extension: null,
    command: null,
    repository: null,
    default: null,
    ...patch,
});

export const QUESTIONS: Question[] = [
    question({
        id: 'cron_schedule:nightly',
        type: 'cron_schedule',
        subject: 'nightly',
        title: 'When should nightly-report run?',
        detail: 'Dokploy runs it from its own scheduler, which has no schedule launchroom can read.',
        command: 'node scripts/report.js --since=24h',
        suggestion: '0 3 * * *',
    }),
    question({
        id: 'value_unknown:ghost:MAIL_PASSWORD',
        type: 'value_unknown',
        wait: 'deploy',
        subject: 'ghost',
        service: 'ghost',
        variable: 'MAIL_PASSWORD',
        title: 'What is MAIL_PASSWORD for ghost?',
        detail: 'Dokploy doesn’t hand out this value. Last changed 4 months ago, used in production.',
    }),
    question({
        id: 'reach_database:pg',
        type: 'reach_database',
        wait: 'copy',
        subject: 'pg',
        title: 'launchroom can’t reach postgres-main yet',
        detail: 'It only listens inside Dokploy’s network. Open it up for the copy, then check again.',
        unlock: 'dokploy_external_port',
    }),
    question({
        id: 'choose_server:p:shop',
        type: 'choose_server',
        subject: 'p:shop',
        title: 'Which server should shop run on?',
        detail: 'shop needs about 3.1 GB memory and 46 GB disk.',
        servers: SERVERS,
    }),
    question({
        id: 'name_taken:p:tools',
        type: 'name_taken',
        wait: 'nothing',
        subject: 'p:tools',
        project: 'p:tools',
        title: 'A project named internal-tools already exists',
        suggestion: 'internal-tools-2',
    }),
    question({
        id: 'domain_taken:shop.acme.dev',
        type: 'domain_taken',
        wait: 'nothing',
        subject: 'shop.acme.dev',
        title: 'shop.acme.dev is already used by storefront in launchroom',
        detail: 'Leave it there, or move it to the imported web.',
    }),
];

const blueprintService = (
    key: string,
    kind: App.Enums.ServiceKind,
    notes: App.Data.Blueprints.BlueprintNote[] = [],
) =>
    ({
        key,
        name: key,
        kind,
        notes,
    }) as unknown as App.Data.Blueprints.BlueprintService;

const fit = (
    serverName: string | null,
    fits = true,
    problems: string[] = [],
): App.Data.Imports.PlanFit => ({
    memoryMb: 3100,
    diskMb: 46_000,
    platform: null,
    serverId: serverName ? 'srv_1' : null,
    serverName,
    fits,
    problems,
});

export const PLAN: App.Data.Imports.ImportPlan = {
    buckets: [],
    projects: [
        {
            key: 'p:shop',
            name: 'shop',
            blueprint: {
                name: 'shop',
                version: 1,
                sharedVariables: [],
                services: [
                    blueprintService('web', 'app'),
                    blueprintService('worker', 'worker', [
                        {
                            kind: 'translated',
                            message:
                                'Built with Nixpacks at the source; launchroom detects the build itself.',
                            field: null,
                            line: null,
                        },
                    ]),
                    blueprintService('ghost', 'app'),
                    blueprintService('postgres-main', 'database', [
                        {
                            kind: 'warning',
                            message:
                                'The roles reporting and backup aren’t recreated; one launchroom user owns both databases.',
                            field: null,
                            line: null,
                        },
                    ]),
                ],
            },
            sourceProjects: ['shop', 'blog'],
            fit: fit(null, false, [
                'Needs a server with 3.1 GB memory free; fra-1 has 5.8 GB, home-nuc 2.1 GB.',
            ]),
            literals: [],
            joinedBecause:
                'web, worker and ghost share postgres-main, so blog joins shop as one project.',
            notes: [],
        },
        {
            key: 'p:tools',
            name: 'internal-tools-2',
            blueprint: {
                name: 'internal-tools-2',
                version: 1,
                sharedVariables: [],
                services: [
                    blueprintService('metabase', 'image'),
                    blueprintService('redis', 'database'),
                ],
            },
            sourceProjects: ['tools'],
            fit: fit('fra-1'),
            literals: [],
            joinedBecause: null,
            notes: [],
        },
    ],
    services: [
        {
            ref: 'web',
            name: 'web',
            sourceProject: 'shop',
            status: 'ready',
            database: false,
            project: 'p:shop',
            key: 'web',
            reason: null,
        },
        {
            ref: 'worker',
            name: 'worker',
            sourceProject: 'shop',
            status: 'ready',
            database: false,
            project: 'p:shop',
            key: 'worker',
            reason: null,
        },
        {
            ref: 'nightly',
            name: 'nightly-report',
            sourceProject: 'shop',
            status: 'needs_you',
            database: false,
            project: 'p:shop',
            key: 'nightly',
            reason: null,
        },
        {
            ref: 'pg',
            name: 'postgres-main',
            sourceProject: 'shop',
            status: 'ready',
            database: true,
            project: 'p:shop',
            key: 'postgres-main',
            reason: null,
        },
        {
            ref: 'ghost',
            name: 'ghost',
            sourceProject: 'blog',
            status: 'ready',
            database: false,
            project: 'p:shop',
            key: 'ghost',
            reason: null,
        },
        {
            ref: 'stack',
            name: 'metabase',
            sourceProject: 'tools',
            status: 'ready',
            database: false,
            project: 'p:tools',
            key: 'metabase',
            reason: null,
        },
        {
            ref: 'cache',
            name: 'redis',
            sourceProject: 'tools',
            status: 'ready',
            database: true,
            project: 'p:tools',
            key: 'redis',
            reason: null,
        },
        {
            ref: 'edge',
            name: 'edge-functions',
            sourceProject: 'tools',
            status: 'cant_import',
            database: false,
            project: null,
            key: null,
            reason: 'Runs only as serverless functions.',
        },
    ],
    data: [
        {
            key: 'data:pg:shop',
            project: 'p:shop',
            service: 'postgres-main',
            source: 'pg',
            dumpEngine: 'postgres',
            path: 'url',
            sourceDatabase: 'shop',
            targetDatabase: 'shop',
            urlRef: 'v4',
            backup: null,
            unlock: 'dokploy_external_port',
            expectedBytes: 12.1 * 1024 ** 3,
            question: 'reach_database:pg',
            environment: null,
            profile: null,
            sameHost: null,
        },
        {
            key: 'data:pg:ghost',
            project: 'p:shop',
            service: 'postgres-main',
            source: 'pg',
            dumpEngine: 'postgres',
            path: 'url',
            sourceDatabase: 'ghost',
            targetDatabase: 'ghost',
            urlRef: 'v5',
            backup: null,
            unlock: 'dokploy_external_port',
            expectedBytes: 2.1 * 1024 ** 3,
            question: 'reach_database:pg',
            environment: null,
            profile: null,
            sameHost: null,
        },
    ],
    volumes: [],
    domains: [],
    links: [],
    questions: QUESTIONS,
    warnings: [
        'SENTRY_DSN in web still points at sentry.dokploy.acme.dev, which stays on Dokploy.',
    ],
    environments: [],
};

export const STATS: App.Data.Imports.Pages.ImportPlanStatsData = {
    projects: 2,
    environments: 3,
    apps: 4,
    databases: 2,
    crons: 1,
    volumes: 1,
    domains: 3,
    expectedBytes: 14.2 * 1024 ** 3,
    unchanged: 5,
    imported: 7,
};

const tile = (
    key: string,
    name: string,
    logo: string,
    subtitle: string,
    group: 'public' | 'app' | 'data',
) =>
    ({
        key,
        name,
        kind: group === 'data' ? 'database' : 'app',
        logo,
        subtitle,
        group,
        port: null,
        public: group === 'public',
        replicas: 1,
        cpus: 0.5,
        memoryMb: 512,
        volumes: 0,
        variables: [],
        notes: [],
        choice: null,
        privatePorts: [],
        firewallExceptions: [],
    }) as App.Data.Blueprints.BlueprintServicePreviewData;

export const PREVIEWS: Record<
    string,
    App.Data.Blueprints.BlueprintPreviewData
> = {
    'p:shop': {
        services: [
            tile('web', 'web', 'nextjs', 'Built from acme/shop', 'public'),
            tile('ghost', 'ghost', 'ghost', 'Built from acme/blog', 'public'),
            tile('worker', 'worker', 'worker', 'Worker of web', 'app'),
            tile(
                'postgres-main',
                'postgres-main',
                'postgres',
                'Managed PostgreSQL 17',
                'data',
            ),
        ],
        edges: [
            { from: 'web', to: 'postgres-main', type: 'connection' },
            { from: 'ghost', to: 'postgres-main', type: 'connection' },
            { from: 'web', to: 'worker', type: 'process' },
        ],
        cpus: 2,
        memoryMb: 3100,
        volumes: 1,
        sharedVariables: 0,
    },
    'p:tools': {
        services: [
            tile(
                'metabase',
                'metabase',
                'metabase',
                'metabase/metabase:v0.52',
                'public',
            ),
            tile(
                'redis',
                'redis',
                'redis',
                'Managed Redis 7, starts empty',
                'data',
            ),
        ],
        edges: [{ from: 'metabase', to: 'redis', type: 'connection' }],
        cpus: 1,
        memoryMb: 1024,
        volumes: 1,
        sharedVariables: 0,
    },
};

const item = (
    patch: Partial<Item> &
        Pick<Item, 'id' | 'kind' | 'label' | 'step' | 'status'>,
): Item => ({
    key: patch.id,
    detail: null,
    steps: [],
    failedStep: null,
    message: null,
    expectedBytes: null,
    copiedBytes: null,
    attempts: 1,
    startedAt: null,
    finishedAt: null,
    href: null,
    question: null,
    resumeAt: null,
    canRetry: false,
    canSkip: false,
    skipWarning: null,
    canCopyLatest: false,
    canUpload: false,
    ...patch,
});

const PROJECT_STEPS: App.Enums.Imports.ImportItemStep[] = [
    'create',
    'prepare',
    'wait_for_data',
    'deploy',
    'health',
    'ready',
];
const DATA_STEPS: App.Enums.Imports.ImportItemStep[] = [
    'reach',
    'copy',
    'verify',
    'done',
];
const DOMAIN_STEPS: App.Enums.Imports.ImportItemStep[] = ['dns', 'live'];

export function runProjects(
    state: 'running' | 'partial' | 'done',
): App.Data.Imports.Pages.ImportRunProjectData[] {
    const done = state === 'done';

    return [
        {
            buckets: [],
            key: 'p:shop',
            name: 'shop',
            projectId: 'prj_shop',
            href: '/p/prj_shop',
            project: item({
                id: 'iri_shop',
                kind: 'project',
                label: 'shop',
                steps: PROJECT_STEPS,
                step: done ? 'ready' : 'wait_for_data',
                status: done ? 'done' : 'running',
            }),
            environments: [
                item({
                    id: 'iri_staging',
                    kind: 'project',
                    label: 'staging',
                    detail: 'Persistent environment',
                    steps: PROJECT_STEPS,
                    step: done ? 'ready' : 'create',
                    status: done ? 'done' : 'pending',
                }),
            ],
            databases: [
                item({
                    id: 'iri_pg_shop',
                    kind: 'database',
                    label: 'postgres-main',
                    detail: 'shop → shop',
                    steps: DATA_STEPS,
                    step: done ? 'done' : 'copy',
                    status: done ? 'done' : 'running',
                    expectedBytes: 12.1 * 1024 ** 3,
                    copiedBytes: done ? 12.1 * 1024 ** 3 : 5.2 * 1024 ** 3,
                    startedAt: minutesAgo(9),
                }),
                state === 'running'
                    ? item({
                          id: 'iri_pg_blog',
                          kind: 'database',
                          label: 'postgres-main',
                          detail: 'ghost → ghost',
                          steps: DATA_STEPS,
                          step: 'reach',
                          status: 'waiting',
                          expectedBytes: 2.1 * 1024 ** 3,
                          message: 'Waits for postgres-main to be reachable',
                      })
                    : item({
                          id: 'iri_pg_blog',
                          kind: 'database',
                          label: 'postgres-main',
                          detail: 'ghost → ghost',
                          steps: DATA_STEPS,
                          step: 'verify',
                          failedStep: 'verify',
                          status: 'failed',
                          attempts: 2,
                          expectedBytes: 2.1 * 1024 ** 3,
                          copiedBytes: 2.1 * 1024 ** 3,
                          message:
                              'The copy brought 14 tables, but the database here has 12. Retry the copy.',
                          canRetry: true,
                          canSkip: true,
                          skipWarning: SKIP_DATABASE_WARNING,
                      }),
            ],
            volumes: [
                item({
                    id: 'iri_vol',
                    kind: 'volume',
                    label: '/var/lib/ghost/content',
                    detail: 'ghost, starts empty',
                    steps: ['upload', 'fill', 'filled'],
                    step: 'filled',
                    status: 'done',
                }),
            ],
            domains: [
                item({
                    id: 'iri_dom_shop',
                    kind: 'domain',
                    label: 'shop.acme.dev',
                    detail: 'Still served by Dokploy',
                    steps: DOMAIN_STEPS,
                    step: 'dns',
                    status: 'waiting',
                }),
                item({
                    id: 'iri_dom_blog',
                    kind: 'domain',
                    label: 'blog.acme.dev',
                    detail: 'Still served by Dokploy',
                    steps: DOMAIN_STEPS,
                    step: 'dns',
                    status: 'waiting',
                }),
            ],
        },
        {
            buckets: [],
            key: 'p:tools',
            name: 'internal-tools-2',
            projectId: done || state === 'partial' ? 'prj_tools' : null,
            href: done || state === 'partial' ? '/p/prj_tools' : null,
            project: item({
                id: 'iri_tools',
                kind: 'project',
                label: 'internal-tools-2',
                steps: PROJECT_STEPS,
                step: state === 'running' ? 'deploy' : 'ready',
                status: state === 'running' ? 'running' : 'done',
            }),
            environments: [],
            databases: [],
            volumes: [],
            domains: [],
        },
    ];
}

export const PROGRESS: App.Data.Imports.Pages.ImportRunProgressData = {
    projectsTotal: 2,
    projectsReady: 0,
    bytesExpected: 14.2 * 1024 ** 3,
    bytesCopied: 5.2 * 1024 ** 3,
    issues: 0,
    resumedAt: minutesAgo(4),
};

export const DONE_ISSUES: App.Data.Imports.Pages.ImportDoneData = {
    urlMap: [],
    tone: 'warning',
    title: '1 of 2 projects runs fully on launchroom. 1 needs attention.',
    rows: [
        {
            tone: 'failed',
            title: 'postgres-main → ghost failed',
            detail: 'The copy brought 14 tables, but the database here has 12. Retry the copy.',
            href: '#iri_pg_blog',
        },
        {
            tone: 'warning',
            title: 'nightly-report stays on Dokploy',
            detail: 'You chose to keep it at the source.',
            href: null,
        },
        {
            tone: 'active',
            title: 'internal-tools-2 runs on launchroom',
            detail: null,
            href: '/p/prj_tools',
        },
    ],
    staysAtSource: [
        'Your apps on Dokploy keep running until you switch their domains.',
    ],
    domainsToSwitch: 2,
    tokenDeleted: true,
    revokeHint: 'Revoke the key in Dokploy under Settings, Profile, API keys.',
};

export const DONE_OK: App.Data.Imports.Pages.ImportDoneData = {
    urlMap: [],
    tone: 'active',
    title: 'Both projects run on launchroom',
    rows: [],
    staysAtSource: [
        'Your apps on Dokploy keep running until you switch their domains.',
    ],
    domainsToSwitch: 2,
    tokenDeleted: false,
    revokeHint:
        'The connection stays so the next import needs no key. Disconnect it under Imports.',
};

const record = (type: string, name: string, value: string) => ({
    type,
    name,
    value,
});

export function cutoverDomain(
    state: App.Enums.Imports.CutoverState,
    hostname = 'shop.acme.dev',
    /** The source hosts the zone: its current records show above launchroom's. */
    atSource = false,
): App.Data.Imports.Pages.ImportCutoverDomainData {
    return {
        itemId: `iri_${hostname}`,
        hostname,
        project: 'shop',
        service: 'web',
        serviceHref: '/p/prj_shop',
        launchroomUrl: 'https://web-shop.203-0-113-10.sslip.io',
        state,
        dnsAtSource: atSource,
        sourceRecords: atSource ? [`A ${hostname} 76.76.21.21`] : [],
        records: [record('A', hostname, '203.0.113.10')],
        check:
            state === 'at_source'
                ? null
                : {
                      status: state === 'live' ? 'ok' : 'mismatch',
                      hostname,
                      addresses:
                          state === 'live'
                              ? ['203.0.113.10']
                              : ['198.51.100.7'],
                      expected: ['203.0.113.10'],
                      cname: null,
                      message:
                          state === 'live'
                              ? `${hostname} points here.`
                              : `${hostname} still points at 198.51.100.7.`,
                      checkedAt: minutesAgo(0.3),
                      proxy: null,
                      reachedOverHttp: state === 'live',
                      zone: 'acme.dev',
                      provider: null,
                      nextCheckAt: minutesAgo(-0.5),
                  },
    } as App.Data.Imports.Pages.ImportCutoverDomainData;
}

export const COPY_LATEST: App.Data.Imports.Pages.ImportCopyLatestData[] = [
    {
        itemId: 'iri_pg_shop',
        label: 'postgres-main → shop',
        running: false,
        copiedAt: minutesAgo(48),
        canRun: true,
        blocked: null,
        estimate:
            'The first copy took 6 min for 4.2 GB (1.3 million rows), so the final copy takes about as long.',
        consequence:
            'Its apps here show a maintenance page until the copy is in. Writes made on Dokploy after the copy starts are lost, so stop the app there first.',
    },
    {
        itemId: 'iri_pg_blog',
        label: 'postgres-main → ghost',
        running: false,
        copiedAt: null,
        canRun: false,
        blocked: 'Runs once the first copy finished.',
        estimate: null,
        consequence:
            'Its apps here show a maintenance page until the copy is in. Writes made on Dokploy after the copy starts are lost, so stop the app there first.',
    },
];
