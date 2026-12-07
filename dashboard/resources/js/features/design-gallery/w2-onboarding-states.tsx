import type { ReactNode } from 'react';
import { GetStarted } from '@/features/onboarding/get-started';

export const title = 'Get started';

/**
 * Get started in the U07 order (server, first app, your own domain, deploys
 * on every push, backups) with sample data: fresh, half done, settled with
 * skipped steps, complete, a down server, and a team owner's checklist with
 * no server (U06). Buttons act on sample ids only.
 */

type Onboarding = App.Data.Instance.OnboardingData;
type Step = App.Data.Instance.OnboardingStepData;
type StepId = App.Enums.Instance.OnboardingStep;
type Server = App.Data.Servers.ServerData;

const ORDER: StepId[] = ['server', 'project', 'domain', 'github', 'backups'];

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
            <Frame label="Only optional steps left">
                <GetStarted
                    onboarding={sample({
                        server: 'done',
                        project: 'done',
                        domain: 'skipped',
                        github: 'done',
                        backups: 'skipped',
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
