import type { ReactNode } from 'react';
import { Callout } from '@/components/patterns/callout';
import { Button } from '@/components/ui/button';
import { FailureCard } from '@/features/deployments/failure-card';
import {
    ROLLBACK_CONSEQUENCE,
    RollbackRows,
} from '@/features/deployments/rollback-rows';
import { ServiceWhyCard } from '@/features/service-status/service-why';

/**
 * Deploys and failures (D118) with sample data, for review and
 * screenshots: the failure card's asks (a missing secret, room for one
 * copy), not enough memory with what uses it, a deep link to a setting,
 * an unknown failure with its docs, "See why" for a service, and the
 * rollback dialog's diff. Buttons do nothing here.
 */

type Detail = App.Data.Deployments.DeploymentDetailData;
type Summary = App.Data.Deployments.DeploymentSummaryData;
type Explanation = App.Data.Deployments.FailureExplanationData;

const minutes = (offset: number): string =>
    new Date(Date.now() + offset * 60_000).toISOString();

function summary(overrides: Partial<Summary> = {}): Summary {
    return {
        id: 'dpl_01JD8ZQ7X3',
        status: 'failed',
        statusLabel: 'Failed',
        trigger: 'config',
        projectId: 'prj_gallery',
        serviceId: 'svc_gallery',
        serviceName: 'web',
        serviceSlug: 'web',
        environmentId: 'env_gallery',
        environmentName: 'production',
        gitRef: 'refs/heads/main',
        commitSha: '3b7d5e1c9a0f4e2d8b6a1c3e5f7a9b0c2d4e6f80',
        commitMessage: 'fix: order totals with discounts',
        commitAuthor: 'mara',
        actorName: 'Mara',
        failureClass: 'config_error',
        failureSummary: null,
        isActive: false,
        urls: [],
        queuedAt: minutes(-3),
        startedAt: minutes(-3),
        finishedAt: minutes(-3),
        durationSeconds: 1,
        rollbackOfId: null,
        canRollback: false,
        commitAuthorAvatarUrl: null,
        stopped: null,
        rollbackReason: null,
        probationUntil: null,
        title: 'GREETING added',
        rolledBackBecause: null,
        preview: null,
        note: null,
        canCompare: false,
        ...overrides,
    };
}

function detail(
    failureClass: App.Enums.DeploymentFailureClass,
    explanation: Explanation | null,
    message: string | null = null,
): Detail {
    return {
        deployment: summary({ failureClass }),
        projectName: 'shop',
        revision: 4,
        steps: [],
        failure: {
            class: failureClass,
            title: 'Build failed',
            message,
            hint: 'A build step exited with an error. The first error line is highlighted in the build log.',
            docs: 'troubleshooting/builds#reading-a-failed-build',
        },
        config: [],
        env: [],
        canRedeploy: true,
        canCancel: false,
        canPromote: false,
        failureExplanation: explanation,
        buildHistory: [],
        logo: 'nextjs',
        builtOn: null,
        serving: {
            id: 'dpl_01JD8Y',
            commitSha: 'a91c0e2f3b4d5c6e7f8091a2b3c4d5e6f7081920',
            commitMessage: 'feat: gift cards',
            status: 'active',
            queuedAt: minutes(-90),
            finishedAt: minutes(-88),
            title: null,
            trigger: 'push',
        },
        previous: null,
        compareUrl: null,
        configErrors: null,
        buildServer: null,
        servers: [],
        supersededBy: null,
        expectsRelease: false,
        newer: null,
        older: null,
        checks: null,
        canSkipChecks: false,
        securityPatches: [],
        missingParts: [],
        servedByEdge: null,
        undo: null,
    };
}

function explanation(overrides: Partial<Explanation>): Explanation {
    return {
        key: 'gallery',
        title: '',
        cause: '',
        fix: '',
        action: null,
        params: {},
        answer: null,
        docs: null,
        secrets: [],
        memory: null,
        ...overrides,
    };
}

const memory: App.Data.Deployments.MemoryUsageData = {
    serverId: 'srv_gallery',
    serverName: 'fra-1',
    serverHref: '#',
    needMb: 128,
    freeMb: 44,
    users: [
        {
            name: 'postgres',
            projectName: 'shop',
            environmentName: 'production',
            memoryMb: 612,
            href: '#',
            hibernateHref: null,
        },
        {
            name: 'umami',
            projectName: 'analytics',
            environmentName: 'production',
            memoryMb: 384,
            href: '#',
            hibernateHref: '#',
        },
        {
            name: 'api',
            projectName: 'shop',
            environmentName: 'staging',
            memoryMb: 256,
            href: '#',
            hibernateHref: null,
        },
    ],
    more: 4,
};

const noop = () => undefined;

function status(
    reason: App.Enums.NodeStatusReason,
    state: App.Enums.StatusTone,
    cause: string | null,
    remedy: App.Enums.ServiceRemedy | null,
): App.Data.Canvas.NodeStatusData {
    return {
        state,
        reason,
        label: reason,
        since: minutes(-120),
        deploymentId: 'dpl_1',
        detail: null,
        cause,
        remedy,
        storageId: null,
    };
}

export default function DeployFailureStates() {
    return (
        <div className="grid gap-8">
            <Frame label="A secret the app needs, asked before the build">
                <FailureCard
                    detail={detail(
                        'config_error',
                        explanation({
                            key: 'missing_secret',
                            title: 'RAILS_MASTER_KEY is missing',
                            cause: 'The app needs RAILS_MASTER_KEY to start. It isn’t set for this environment.',
                            fix: 'Paste its value here. launchroom saves it as a secret and deploys again.',
                            action: 'provide_secrets',
                            params: { name: 'RAILS_MASTER_KEY' },
                            docs: 'troubleshooting/builds#a-secret-the-app-needs-is-missing',
                            secrets: [
                                {
                                    name: 'RAILS_MASTER_KEY',
                                    reason: 'the contents of config/master.key',
                                },
                            ],
                        }),
                    )}
                    errorLine={null}
                    onJump={noop}
                    canFix
                />
            </Frame>
            <Frame label="Room for one copy: the short gap">
                <FailureCard
                    detail={detail(
                        'placement_error',
                        explanation({
                            key: 'short_gap',
                            title: 'fra-1 has room for one copy',
                            cause: 'An update starts the new version next to the current one and switches over once it is healthy. That needs memory for two copies, and fra-1 has 44 MB left.',
                            fix: 'Apply with a short gap: the current copy stops first and the new one starts in its place, usually a few seconds offline. Or free memory on the server and deploy again.',
                            action: 'short_gap',
                            params: { serverName: 'fra-1' },
                            docs: 'troubleshooting/builds#not-enough-memory-to-start-the-new-version',
                            memory,
                        }),
                    )}
                    errorLine={null}
                    onJump={noop}
                    canFix
                />
            </Frame>
            <Frame label="Not enough memory, even for one copy">
                <FailureCard
                    detail={detail(
                        'placement_error',
                        explanation({
                            key: 'not_enough_memory',
                            title: 'Not enough free memory on fra-1',
                            cause: 'One copy needs about 128 MB, and the most any server has left is 44 MB.',
                            fix: 'Stop or hibernate a service you don’t need, or add a server, then deploy again. Nothing changed for the version that is running.',
                            docs: 'troubleshooting/builds#not-enough-memory-to-start-the-new-version',
                            memory: { ...memory, more: 0 },
                        }),
                    )}
                    errorLine={null}
                    onJump={noop}
                    canFix
                />
            </Frame>
            <Frame label="A fix that opens the setting">
                <FailureCard
                    detail={detail(
                        'health_timeout',
                        explanation({
                            key: 'health_auth',
                            title: 'Your app answers the health check with HTTP 401',
                            cause: 'The app is running, but it asks the health check to sign in. Usually a login wall or an auth middleware covers the checked path.',
                            fix: 'Point the health check at a public page that answers without signing in (such as /up or /health), or let the check through your auth or rate limiter.',
                            action: 'open_setting',
                            params: {
                                section: 'deploy',
                                label: 'Health check',
                                field: 'healthcheck',
                            },
                            docs: 'troubleshooting/health-checks#health-check-failed-your-app-asks-the-check-to-sign-in',
                        }),
                    )}
                    errorLine={null}
                    onJump={noop}
                    canFix
                />
            </Frame>
            <Frame label="A failure launchroom doesn't know">
                <FailureCard
                    detail={detail(
                        'build_error',
                        null,
                        'Build failed (build): process "/bin/sh -c bundle exec rake assets:precompile" did not complete successfully: exit code: 1',
                    )}
                    errorLine={null}
                    onJump={noop}
                    canFix
                />
            </Frame>
            <Frame label="See why: a crash">
                <ServiceWhyCard
                    status={status(
                        'crashed',
                        'failed',
                        'ran out of memory',
                        'restart',
                    )}
                    name="web"
                    logsHref="#"
                    remedy={
                        <Button variant="outline" size="sm">
                            Restart
                        </Button>
                    }
                />
            </Frame>
            <Frame label="See why: a server that never started it">
                <ServiceWhyCard
                    status={status(
                        'not_running',
                        'warning',
                        'sent to fra-1',
                        'start_containers',
                    )}
                    name="web"
                    logsHref="#"
                    remedy={
                        <Button variant="outline" size="sm">
                            Start
                        </Button>
                    }
                />
            </Frame>
            <Frame label="See why: its server is offline">
                <ServiceWhyCard
                    status={status(
                        'server_down',
                        'failed',
                        'fra-1 is offline',
                        null,
                    )}
                    name="web"
                    logsHref="#"
                />
            </Frame>
            <Frame label="A settings change that failed">
                <FailureCard
                    detail={{
                        ...detail(
                            'runtime_error',
                            null,
                            'The app exited with code 1.',
                        ),
                        undo: {
                            items: [
                                {
                                    path: 'services.svc_gallery.deploy.startCommand',
                                    label: 'Start command changed',
                                },
                                {
                                    path: 'services.svc_gallery.variables.var_1',
                                    label: 'DATABASE_URL removed',
                                },
                            ],
                            kept: [
                                'GREETING changed. It was changed again since, and that change stays.',
                            ],
                            stagesOnly: true,
                            changesOtherEnvironments: false,
                        },
                    }}
                    errorLine={43}
                    excerpt={[
                        { number: 42, text: '> node server.js' },
                        {
                            number: 43,
                            text: 'Error: Missing DATABASE_URL. Set it to the connection string of your database, for example postgresql://user:password@host:5432/app?sslmode=require',
                        },
                        { number: 44, text: 'Node.js v22.11.0' },
                    ]}
                    fromApp
                    onJump={() => undefined}
                    canFix
                />
            </Frame>
            <Frame label="Roll back: what changes">
                <div className="rounded-2xl border bg-card p-5 shadow-card">
                    <p className="mb-3 type-heading">
                        Roll back web to a91c0e2?
                    </p>
                    <RollbackRows
                        current={summary({
                            commitSha:
                                '3b7d5e1c9a0f4e2d8b6a1c3e5f7a9b0c2d4e6f80',
                            commitMessage: 'fix: order totals with discounts',
                        })}
                        target={{
                            commitSha:
                                'a91c0e2f3b4d5c6e7f8091a2b3c4d5e6f7081920',
                            commitMessage: 'feat: gift cards',
                            queuedAt: minutes(-90),
                            title: null,
                            trigger: 'push',
                        }}
                        preview={{
                            secrets: ['STRIPE_KEY'],
                            pausesAutoDeploy: true,
                            items: [
                                {
                                    path: 'services.svc_web.variables.var_1',
                                    kind: 'removed',
                                    effect: 'restart',
                                    promotion: 'structural',
                                    label: 'web: variable GREETING removed',
                                    serviceId: 'svc_web',
                                    before: null,
                                    after: null,
                                },
                                {
                                    path: 'services.svc_web.connectionVariables.var_2',
                                    kind: 'removed',
                                    effect: 'restart',
                                    promotion: 'structural',
                                    label: 'web: connection variable DATABASE_URL removed',
                                    serviceId: 'svc_web',
                                    before: null,
                                    after: null,
                                },
                                {
                                    path: 'services.svc_web.deploy.port',
                                    kind: 'changed',
                                    effect: 'restart',
                                    promotion: 'structural',
                                    label: 'web: port',
                                    serviceId: 'svc_web',
                                    before: '3000',
                                    after: '8080',
                                },
                            ],
                        }}
                    />
                    <p className="mt-3 type-body text-muted-foreground">
                        {ROLLBACK_CONSEQUENCE}
                    </p>
                </div>
            </Frame>
            <Frame label="Deployments while a rollback is live">
                <Callout tone="info" title="web runs an older version">
                    Rolled back to a91c0e2 3 minutes ago: launchroom rolled it
                    back after it kept crashing. A new deploy replaces it.
                </Callout>
            </Frame>
        </div>
    );
}

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-small text-muted-foreground">{label}</p>
            <div className="max-w-[760px]">{children}</div>
        </div>
    );
}
