import type { ReactNode } from 'react';
import { GetStarted } from '@/features/onboarding/get-started';

export const title = 'Get started';

/**
 * Get started in the U07 order (server, first app, your own domain, deploys
 * on every push, backups and updates, alerts) with sample data: fresh, half
 * done, each part of the backups and alerts steps, settled with skipped
 * steps, complete, a down server, and a team owner's checklist with
 * no server (U06). Buttons act on sample ids only.
 */

type Onboarding = App.Data.Instance.OnboardingData;
type Step = App.Data.Instance.OnboardingStepData;
type StepId = App.Enums.Instance.OnboardingStep;
type Server = App.Data.Servers.ServerData;

const ORDER: StepId[] = [
    'server',
    'project',
    'domain',
    'github',
    'backups',
    'alerts',
];

const channel: App.Data.Alerts.AlertChannelData = {
    id: 'nch_gallery',
    kind: 'slack',
    name: 'Slack',
    hint: 'hooks.slack.com …x7Qd',
    recipients: [],
    enabled: true,
    minSeverity: 'warning',
    lastDeliveryAt: new Date().toISOString(),
    lastDeliveryOk: true,
    lastError: null,
    canManage: true,
    fallback: false,
    allowPrivateHosts: false,
    events: [],
};

const outage: App.Data.Alerts.OutageCoverageData = {
    serverName: 'fra-1',
    outsideServerName: null,
    fallbackEmailAvailable: true,
    monitorUrl: 'https://launchroom.example.com/up/ready',
    publicAddress: true,
};

const key = (name: string, label: string) => ({
    key: name,
    label,
    secret: true,
    required: true,
    hint: null,
    placeholder: null,
});

const mailProviders = [
    {
        id: 'resend',
        name: 'Resend',
        logo: 'resend',
        usesApi: true,
        fields: [key('RESEND_API_KEY', 'API key')],
    },
    {
        id: 'postmark',
        name: 'Postmark',
        logo: 'postmark',
        usesApi: true,
        fields: [key('POSTMARK_TOKEN', 'Server API token')],
    },
] as App.Data.Mail.MailProviderData[];

function alerts(
    over: Partial<App.Data.Instance.OnboardingAlertsData> = {},
): App.Data.Instance.OnboardingAlertsData {
    return {
        channels: [],
        canManage: true,
        mailConfigured: false,
        canSetUpEmail: true,
        mailProviders,
        defaultEmail: 'mara@example.com',
        outage,
        ...over,
    };
}

const updates: App.Data.Updates.UpdatePreferencesData = {
    channel: 'stable',
    autoUpdate: false,
    canAutoUpdate: false,
    windowStart: 2,
    windowEnd: 5,
    timezone: 'Europe/Berlin',
};

function server(over: Partial<Server> = {}): Server {
    return {
        id: 'srv_gallery',
        name: 'fra-1',
        status: 'online',
        roles: ['edge', 'runtime', 'build'],
        isControlPlane: true,
        daemonVersion: '0.1.6',
        lastSeenAt: null,
        mesh: null,
        workloads: 3,
        device: {
            kind: 'cloud',
            detected: 'cloud',
            overridden: false,
            model: null,
            provider: 'hetzner',
            providerName: 'Hetzner Cloud',
            virtualized: true,
        },
        location: null,
        specs: {
            cpus: 4,
            memoryMb: 8192,
            diskTotalMb: 163840,
            arch: 'amd64',
            cpuModel: null,
            osName: 'Ubuntu 24.04',
        },
        openAlerts: [],
        refused: null,
        ...over,
    };
}

const firstApp: App.Data.Instance.FirstAppData = {
    state: 'live',
    projectId: 'prj_gallery',
    projectName: 'shop',
    environmentId: 'env_gallery',
    serviceId: 'svc_gallery',
    serviceName: 'web',
    logo: 'nextjs',
    hostname: 'web-production.shop.203-0-113-7.sslip.io',
    liveSince: null,
    deploymentId: null,
    startedAt: null,
    steps: [],
    suggestGit: false,
    seen: false,
};

function sample(
    status: Partial<Record<StepId, Step['status']>>,
    over: Partial<Onboarding> = {},
): Onboarding {
    const scope = over.scope ?? 'instance';
    const steps: Step[] = ORDER.filter(
        (id) => scope === 'instance' || id !== 'domain',
    ).map((id) => ({
        id,
        status: status[id] ?? 'pending',
        skippable: id !== 'server' && id !== 'project',
    }));
    const done = steps.filter((step) => step.status === 'done').length;
    const skipped = steps.filter((step) => step.status === 'skipped').length;

    return {
        steps,
        progress: {
            done,
            skipped,
            total: steps.length,
            settled: done + skipped === steps.length,
            complete: done === steps.length,
            dismissed: false,
        },
        server: server(),
        serverAddress: '203.0.113.7',
        githubConnected: status.github === 'done',
        githubAppName: null,
        appsDomain: status.domain === 'done' ? 'apps.example.com' : null,
        edgeAddresses: ['203.0.113.7'],
        freeWildcard: '*.203-0-113-7.sslip.io',
        dashboardHost: 'launchroom.example.com',
        teamBackupsConfigured: status.backups === 'done',
        recoveryKit: {
            destinationConfigured: status.backups === 'done',
            passphraseSet: status.backups === 'done',
            passphraseSetAt: null,
            kitDownloadedAt: null,
            kitConfirmedAt: status.backups === 'done' ? '2026-11-20' : null,
            needsAttention: status.backups !== 'done',
        },
        projectCount: status.project === 'done' ? 1 : 0,
        canCreateProject: true,
        githubInstallUrl: null,
        githubAccount: status.github === 'done' ? 'acme' : null,
        gitConnection: null,
        gitProvider: null,
        githubRepositories: status.github === 'done' ? 12 : 0,
        canConnectGitHub: true,
        recommendTwoFactor: false,
        appsDomainVerified: status.domain === 'done' ? true : null,
        smallServerHint: null,
        firstApp: status.project === 'done' ? firstApp : null,
        whatsNext: { customDomain: true, invite: true },
        scope: 'instance',
        serverReadiness: {
            hasServer: true,
            waitingForApproval: 0,
            canAddServer: true,
        },
        downServers: [],
        downServerCount: 0,
        besideProxy: false,
        dnsProvider: false,
        alerts: alerts(
            scope === 'team'
                ? { canSetUpEmail: false, mailProviders: [], outage: null }
                : status.alerts === 'done'
                  ? { channels: [channel] }
                  : {},
        ),
        updates:
            scope === 'team'
                ? null
                : {
                      ...updates,
                      autoUpdate: status.backups === 'done',
                      canAutoUpdate: status.backups === 'done',
                  },
        canManageBackups: true,
        backupDestinationName:
            status.backups === 'done' ? 'Cloudflare R2' : null,
        sitePreview: null,
        ...over,
    };
}

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <figure className="flex min-w-0 flex-col gap-3">
            <figcaption className="type-label text-muted-foreground">
                {label}
            </figcaption>
            <div className="flex flex-col gap-8 rounded-xl border bg-background p-4 sm:p-8">
                {children}
            </div>
        </figure>
    );
}

export default function W2OnboardingStates() {
    return (
        <div className="mx-auto flex w-full max-w-[768px] flex-col gap-12">
            <Frame label="Fresh: the server is connecting">
                <GetStarted
                    onboarding={sample(
                        {},
                        { server: server({ status: 'pending_approval' }) },
                    )}
                />
            </Frame>
            <Frame label="First app open">
                <GetStarted onboarding={sample({ server: 'done' })} />
            </Frame>
            <Frame label="Half done: your own domain open">
                <GetStarted
                    onboarding={sample({ server: 'done', project: 'done' })}
                />
            </Frame>
            <Frame label="Backups done, updates to decide">
                <GetStarted
                    onboarding={sample(
                        {
                            server: 'done',
                            project: 'done',
                            domain: 'skipped',
                            github: 'done',
                        },
                        {
                            teamBackupsConfigured: true,
                            backupDestinationName: 'Cloudflare R2',
                            recoveryKit: {
                                destinationConfigured: true,
                                passphraseSet: true,
                                passphraseSetAt: null,
                                kitDownloadedAt: null,
                                kitConfirmedAt: '2026-11-20',
                                needsAttention: false,
                            },
                            updates: { ...updates, canAutoUpdate: true },
                        },
                    )}
                />
            </Frame>
            <Frame label="Alerts open, email not set up">
                <GetStarted
                    onboarding={sample({
                        server: 'done',
                        project: 'done',
                        domain: 'skipped',
                        github: 'done',
                        backups: 'done',
                    })}
                />
            </Frame>
            <Frame label="Team member without the rights for alerts and backups">
                <GetStarted
                    onboarding={sample(
                        {
                            server: 'done',
                            project: 'done',
                            github: 'done',
                        },
                        {
                            scope: 'team',
                            canManageBackups: false,
                            alerts: alerts({
                                canManage: false,
                                canSetUpEmail: false,
                                mailProviders: [],
                                outage: null,
                            }),
                        },
                    )}
                />
            </Frame>
            <Frame label="Only optional steps left">
                <GetStarted
                    onboarding={sample({
                        server: 'done',
                        project: 'done',
                        domain: 'skipped',
                        github: 'done',
                        backups: 'skipped',
                        alerts: 'skipped',
                    })}
                />
            </Frame>
            <Frame label="All done">
                <GetStarted
                    onboarding={sample(
                        {
                            server: 'done',
                            project: 'done',
                            domain: 'done',
                            github: 'done',
                            backups: 'done',
                            alerts: 'done',
                        },
                        { whatsNext: { customDomain: true, invite: false } },
                    )}
                />
            </Frame>
            <Frame label="A server stopped reporting">
                <GetStarted
                    onboarding={sample(
                        {
                            server: 'done',
                            project: 'done',
                            domain: 'skipped',
                            github: 'skipped',
                            backups: 'done',
                            alerts: 'done',
                        },
                        {
                            downServers: [
                                server({
                                    id: 'srv_gallery_2',
                                    name: 'hel-1',
                                    status: 'unreachable',
                                    isControlPlane: false,
                                }),
                            ],
                            downServerCount: 1,
                        },
                    )}
                />
            </Frame>
            <Frame label="Team owner, no server yet">
                <GetStarted
                    onboarding={sample(
                        {},
                        {
                            scope: 'team',
                            server: null,
                            serverAddress: null,
                            freeWildcard: null,
                            serverReadiness: {
                                hasServer: false,
                                waitingForApproval: 0,
                                canAddServer: true,
                            },
                        },
                    )}
                />
            </Frame>
            <Frame label="Team owner, a server waits for approval">
                <GetStarted
                    onboarding={sample(
                        {},
                        {
                            scope: 'team',
                            server: null,
                            serverAddress: null,
                            freeWildcard: null,
                            serverReadiness: {
                                hasServer: false,
                                waitingForApproval: 1,
                                canAddServer: true,
                            },
                        },
                    )}
                />
            </Frame>
        </div>
    );
}
