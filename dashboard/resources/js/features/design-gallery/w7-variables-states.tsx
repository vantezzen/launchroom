import type { ReactNode } from 'react';
import { Callout } from '@/components/patterns/callout';
import { ReasonHint } from '@/components/patterns/reason-hint';
import { StagedBar } from '@/components/patterns/unsaved-bar';
import { Button } from '@/components/ui/button';
import {
    applyLabel,
    discardLabel,
    shortGapLines,
} from '@/features/staged-changes/review-words';
import { UnsetVariablesCard } from '@/features/variables/unset-variables-card';
import { valueWarning } from '@/features/variables/value-check';

/**
 * Variables, staged changes and build settings (D122) with sample data:
 * Build's settings card for a stock Laravel app, an app with a required
 * secret, a plan from a server that doesn't report defaults and everything
 * set; the review's short gap, its disabled Apply with the reason beside
 * it, the staged bar with a reason, and the value warnings. Buttons do
 * nothing here.
 */
export const title = 'Variables, staged changes and build settings';

type Plan = App.Data.Canvas.DetectedPlanData;
type Changes = App.Data.StagedChanges.StagedChangesData;

const ROUTE: [string, string, string] = [
    'prj_gallery',
    'env_gallery',
    'svc_gallery',
];

function plan(overrides: Partial<Plan> = {}): Plan {
    return {
        builder: 'railpack',
        builderReason: 'preset',
        framework: 'Laravel',
        frameworkVersion: null,
        provider: 'php',
        packageManager: 'composer',
        runtime: 'PHP 8.4',
        runtimeSource: 'default',
        packages: [],
        installCommand: 'composer install --no-dev',
        buildCommand: 'npm run build',
        startCommand: null,
        port: 8080,
        healthPath: '/up',
        releaseCommand: 'php artisan migrate --force',
        railpackVersion: null,
        presets: [],
        buildVariables: [],
        runtimeVariableCount: 0,
        envReferences: ['APP_NAME', 'MAIL_HOST'],
        generatedSecrets: [],
        warnings: [],
        planJson: null,
        next: null,
        phpExtensions: [],
        envAliases: [],
        requiredSecrets: [],
        missingSecrets: [],
        volumeSuggestions: [],
        sqliteWarning: null,
        unsetVariables: null,
        ...overrides,
    };
}

const common = (key: string, value: string | null, hasDefault = true) => ({
    key,
    value,
    hasDefault,
});

const laravelCommon = [
    common('APP_NAME', null),
    common('MAIL_MAILER', 'smtp'),
    common('MAIL_HOST', null),
    common('MAIL_PORT', '587'),
    common('MAIL_USERNAME', null, false),
    common('MAIL_PASSWORD', null, false),
    common('MAIL_FROM_ADDRESS', null),
    common('MAIL_FROM_NAME', null),
];

const withoutDefault = [
    'AWS_ACCESS_KEY_ID',
    'AWS_BUCKET',
    'AWS_ENDPOINT',
    'AWS_SECRET_ACCESS_KEY',
    'AWS_URL',
    'DB_CACHE_CONNECTION',
    'DB_URL',
    'LOG_STDERR_FORMATTER',
    'MAIL_SCHEME',
    'MAIL_URL',
    'MEMCACHED_PASSWORD',
    'PAPERTRAIL_URL',
    'POSTMARK_API_KEY',
    'REDIS_URL',
    'REDIS_USERNAME',
    'RESEND_KEY',
    'SESSION_DOMAIN',
    'SESSION_SECURE_COOKIE',
    'SLACK_BOT_USER_OAUTH_TOKEN',
    'SQS_SUFFIX',
];

const withDefault = [
    'APP_DEBUG',
    'APP_ENV',
    'APP_FAKER_LOCALE',
    'APP_FALLBACK_LOCALE',
    'APP_LOCALE',
    'APP_MAINTENANCE_DRIVER',
    'APP_PREVIOUS_KEYS',
    'APP_TIMEZONE',
    'AUTH_GUARD',
    'AUTH_MODEL',
    'AUTH_PASSWORD_BROKER',
    'AWS_DEFAULT_REGION',
    'BCRYPT_ROUNDS',
    'CACHE_PREFIX',
    'CACHE_STORE',
    'DB_CACHE_TABLE',
    'DB_CHARSET',
    'DB_COLLATION',
    'DB_FOREIGN_KEYS',
    'DB_QUEUE',
    'DB_QUEUE_RETRY_AFTER',
    'DB_QUEUE_TABLE',
    'DB_SOCKET',
    'FILESYSTEM_DISK',
    'LOG_CHANNEL',
    'LOG_DAILY_DAYS',
    'LOG_DEPRECATIONS_CHANNEL',
    'LOG_LEVEL',
    'LOG_SLACK_EMOJI',
    'LOG_SLACK_USERNAME',
    'LOG_STACK',
    'MAIL_EHLO_DOMAIN',
    'MAIL_LOG_CHANNEL',
    'MEMCACHED_HOST',
    'MEMCACHED_PORT',
    'QUEUE_CONNECTION',
    'QUEUE_FAILED_DRIVER',
    'REDIS_CACHE_DB',
    'REDIS_CLIENT',
    'REDIS_CLUSTER',
    'REDIS_DB',
    'REDIS_HOST',
    'REDIS_PASSWORD',
    'REDIS_PERSISTENT',
    'REDIS_PORT',
    'REDIS_PREFIX',
    'REDIS_QUEUE',
    'SESSION_COOKIE',
    'SESSION_DRIVER',
    'SESSION_ENCRYPT',
    'SESSION_EXPIRE_ON_CLOSE',
    'SESSION_HTTP_ONLY',
    'SESSION_LIFETIME',
    'SESSION_PATH',
    'SESSION_SAME_SITE',
    'SESSION_TABLE',
    'SQS_PREFIX',
    'SQS_QUEUE',
];

const laravel = plan({
    envReferences: ['APP_NAME'],
    unsetVariables: {
        total:
            laravelCommon.length + withoutDefault.length + withDefault.length,
        defaults: withDefault.length + 6,
        defaultsKnown: true,
        common: laravelCommon,
        withoutDefault,
        withDefault,
    },
});

const rails = plan({
    framework: 'Rails',
    runtime: 'Ruby 3.3',
    envReferences: ['RAILS_MASTER_KEY', 'SMTP_HOST', 'REDIS_URL'],
    requiredSecrets: [
        {
            name: 'RAILS_MASTER_KEY',
            reason: 'the contents of config/master.key',
        },
    ],
    missingSecrets: ['RAILS_MASTER_KEY'],
    unsetVariables: {
        total: 2,
        defaults: 0,
        defaultsKnown: true,
        common: [common('SMTP_HOST', null, false)],
        withoutDefault: ['REDIS_URL'],
        withDefault: [],
    },
});

const unknownDefaults = plan({
    framework: 'Express',
    runtime: 'Node 22',
    envReferences: ['SENTRY_DSN', 'STRIPE_SECRET_KEY', 'S3_BUCKET'],
    unsetVariables: {
        total: 3,
        defaults: 0,
        defaultsKnown: false,
        common: [common('SENTRY_DSN', null, false)],
        withoutDefault: ['S3_BUCKET', 'STRIPE_SECRET_KEY'],
        withDefault: [],
    },
});

const everythingSet = plan({
    unsetVariables: {
        total: 0,
        defaults: 0,
        defaultsKnown: true,
        common: [],
        withoutDefault: [],
        withDefault: [],
    },
});

function changes(overrides: Partial<Changes> = {}): Changes {
    return {
        projectId: 'prj_gallery',
        projectName: 'acme-store',
        environmentId: 'env_gallery',
        environmentName: 'production',
        count: 2,
        neverDeployed: false,
        revision: 4,
        groups: [
            {
                serviceId: 'svc_web',
                name: 'web',
                slug: 'web',
                effect: 'restart',
                items: [],
            },
        ],
        blockers: [],
        canDeploy: true,
        environmentKind: 'production',
        promotedImages: [],
        configFile: null,
        shortGaps: [],
        blockerServiceId: null,
        ...overrides,
    } as Changes;
}

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

function ReviewFooter({ data }: { data: Changes }) {
    const gaps = shortGapLines(data.shortGaps);
    const blocked = data.blockers.length > 0;

    return (
        <div className="flex flex-col gap-3 rounded-xl border bg-card p-4">
            {gaps.ask.length > 0 && (
                <Callout tone="warning" title={gaps.title}>
                    {gaps.body}
                </Callout>
            )}
            {gaps.allowed && (
                <p className="type-small text-muted-foreground">
                    {gaps.allowed}
                </p>
            )}
            <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-3">
                <Button variant="ghost">{discardLabel(data)}</Button>
                <ReasonHint
                    align="end"
                    reason={
                        blocked ? 'Fix the broken reference first.' : undefined
                    }
                    fix={
                        blocked
                            ? { label: 'Open its variables', href: '#' }
                            : undefined
                    }
                >
                    <Button disabled={blocked}>
                        {applyLabel(data, gaps.ask.length > 0)}
                    </Button>
                </ReasonHint>
            </div>
        </div>
    );
}

export default function W7VariablesStates() {
    return (
        <div className="flex flex-col gap-8">
            <State label="Build: a stock Laravel app">
                <UnsetVariablesCard plan={laravel} route={ROUTE} canUpdate />
            </State>
            <div className="grid gap-6 lg:grid-cols-2">
                <State label="Build: a secret the app needs">
                    <UnsetVariablesCard plan={rails} route={ROUTE} canUpdate />
                </State>
                <State label="Build: a server that doesn't report defaults yet">
                    <UnsetVariablesCard
                        plan={unknownDefaults}
                        route={ROUTE}
                        canUpdate={false}
                    />
                </State>
            </div>
            <State label="Build: everything set">
                <UnsetVariablesCard plan={everythingSet} canUpdate={false} />
            </State>
            <div className="grid gap-6 lg:grid-cols-2">
                <State label="Review: an update that needs a short gap">
                    <ReviewFooter
                        data={changes({
                            count: 1,
                            shortGaps: [
                                {
                                    serviceId: 'svc_web',
                                    name: 'web',
                                    serverName: 'fra-1',
                                    allowed: false,
                                },
                                {
                                    serviceId: 'svc_worker',
                                    name: 'worker',
                                    serverName: 'fra-1',
                                    allowed: true,
                                },
                            ],
                        })}
                    />
                </State>
                <State label="Review: a broken reference blocks Apply">
                    <ReviewFooter
                        data={changes({
                            count: 4,
                            groups: [
                                {
                                    serviceId: 'svc_web',
                                    name: 'web',
                                    slug: 'web',
                                    effect: 'restart',
                                    items: [],
                                    note: null,
                                },
                                {
                                    serviceId: 'svc_api',
                                    name: 'api',
                                    slug: 'api',
                                    effect: 'rebuild',
                                    items: [],
                                    note: null,
                                },
                            ],
                            blockers: [
                                'web.DATABASE_URL: ${{postgres.URL}} refers to a variable postgres doesn’t have',
                            ],
                            blockerServiceId: 'svc_web',
                        })}
                    />
                </State>
            </div>
            <State label="Staged bar: Apply blocked, the reason beside it">
                <div className="relative h-20 overflow-hidden rounded-xl border bg-recessed">
                    <StagedBar
                        placement="inline"
                        count={2}
                        summary="web will restart"
                        onReview={() => undefined}
                        onDeploy={() => undefined}
                        disabledReason="Fix the broken reference first"
                    />
                </div>
            </State>
            <State label="Variable value warnings">
                <ul className="flex flex-col gap-1.5 rounded-xl border bg-card p-4 type-small">
                    {['sk_live_51H\n', ' token', 'secret '].map((value) => (
                        <li key={value} className="flex flex-wrap gap-2">
                            <code className="type-mono-small text-muted-foreground">
                                {JSON.stringify(value)}
                            </code>
                            <span>{valueWarning(value)}</span>
                        </li>
                    ))}
                </ul>
            </State>
        </div>
    );
}
