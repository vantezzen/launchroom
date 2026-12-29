import { Link, router } from '@inertiajs/react';
import {
    ArrowUpRight,
    Bell,
    CircleArrowUp,
    DatabaseBackup,
    GitBranch,
    Globe,
    Rocket,
    Server,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { Elapsed } from '@/components/elapsed';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { Callout } from '@/components/patterns/callout';
import { LiveWait } from '@/components/patterns/live-wait';
import { MetaLine } from '@/components/patterns/meta-line';
import { Status } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { AppsDomainPicker } from '@/features/domains/apps-domain-setup';
import { GitHubSetupSteps } from '@/features/git/github-setup-steps';
import { ManifestRedirect } from '@/features/git/manifest-redirect';
import { WebhookReachabilityNote } from '@/features/git/webhook-reachability-note';
import { ServerDevice, serverFacts } from './server-summary';
import { StepCard, StepGroup } from '@/components/steps/step-card';
import type { GuidedStepStatus } from '@/components/steps/step-card';
import { OutsideMonitor } from '@/features/alerts/outage-coverage';
import { AutoUpdateRow } from '@/features/updates/update-preferences';
import { AlertsStep } from './alerts-step';
import { backupsLine, backupsReady, BackupsStep } from './backups-step';
import { DownServers, OnboardingHero, WhatsNext } from './checklist-progress';
import { RunningAutomatically } from './running-automatically';
import { TwoFactorRecommendation } from './two-factor-recommendation';
import {
    needsServer,
    NoServerNotice,
    noServerReason,
} from '@/features/new-project/no-server-notice';
import { ImportEntryRow } from '@/features/imports/import-entry';
import { show as ingressSettings } from '@/routes/servers/ingress';
import { SmallServerHint } from '@/features/servers/small-server-hint';
import { edit as gitSettings } from '@/routes/git';
import { store as startManifest } from '@/routes/git/github/manifest';
import onboardingRoutes from '@/routes/onboarding';
import { show as deploymentShow } from '@/routes/deployments';
import {
    canvas as projectCanvas,
    importMethod as importProject,
    templates as templatesRoute,
} from '@/routes/projects';
import { plural } from '@/lib/format';

type Onboarding = App.Data.Instance.OnboardingData;
type Step = App.Data.Instance.OnboardingStepData;
type StepId = App.Enums.Instance.OnboardingStep;

function update(data: Record<string, string | boolean>) {
    router.patch(onboardingRoutes.update().url, data, {
        preserveScroll: true,
        preserveState: true,
    });
}

type StepView = {
    title: string;
    /** One line under the title: the result when done, the ask when open. */
    line?: ReactNode;
    /** Right side of the collapsed row. */
    aside?: ReactNode;
    body: ReactNode;
};

function SkipLink({
    step,
    label = 'Skip for now',
}: {
    step: Step;
    label?: string;
}) {
    if (!step.skippable) {
        return null;
    }

    return step.status === 'skipped' ? (
        <button
            type="button"
            className="self-start type-small text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            onClick={() => update({ unskip: step.id })}
        >
            Undo skip
        </button>
    ) : step.status === 'pending' ? (
        <button
            type="button"
            className="self-start type-small text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            onClick={() => update({ skip: step.id })}
        >
            {label}
        </button>
    ) : null;
}

function serverView(data: Onboarding, step: Step): StepView {
    const server = data.server;
    const readiness = data.serverReadiness;

    if (step.status === 'done' && server) {
        return {
            title: 'Connect your server',
            line: <MetaLine>{[server.name, ...serverFacts(server)]}</MetaLine>,
            aside: <ServerDevice server={server} size={72} />,
            body: (
                <div className="flex flex-col items-center gap-4 rounded-xl bg-recessed px-6 py-6 text-center sm:flex-row sm:text-left">
                    <ServerDevice server={server} size={160} />
                    <div className="flex flex-col gap-1">
                        <span className="type-heading">{server.name}</span>
                        <Status state="active" label="Online" />
                        {data.serverAddress && (
                            <span className="type-mono-small text-muted-foreground">
                                {data.serverAddress}
                            </span>
                        )}
                    </div>
                </div>
            ),
        };
    }

    // A team owner's team without a server (U06): nothing waits, they add one.
    if (
        data.scope === 'team' &&
        !server &&
        needsServer(readiness) &&
        readiness
    ) {
        return {
            title: 'Add a server',
            line:
                readiness.waitingForApproval > 0
                    ? 'A server joined and waits for approval.'
                    : 'Any Linux machine or Mac. One command installs what it needs.',
            body: (
                <NoServerNotice
                    readiness={readiness}
                    className="rounded-xl border-dashed shadow-none"
                />
            ),
        };
    }

    return {
        title: 'Connect your server',
        line: server
            ? `Waiting for ${server.name} to come online.`
            : 'The installer connects it to this dashboard.',
        body: (
            <LiveWait
                media={<ServerDevice server={server} size={160} />}
                status={
                    server
                        ? `Waiting for ${server.name} to come online`
                        : 'Waiting for this server'
                }
                hint="Usually under a minute after the install finishes. This page updates automatically."
                fallback={
                    <span className="type-small text-muted-foreground">
                        Still waiting? Run{' '}
                        <code className="type-mono-small">
                            ./launchroom status
                        </code>{' '}
                        on the server.
                    </span>
                }
            />
        ),
    };
}

function GitHubConnect() {
    const [organization, setOrganization] = useState('');
    const [showOrganization, setShowOrganization] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const start = (event: FormEvent) => {
        event.preventDefault();
        router.post(
            startManifest().url,
            {
                returnTo: 'onboarding',
                ...(organization.trim() !== ''
                    ? { organization: organization.trim() }
                    : {}),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (failure) => setErrors(failure),
            },
        );
    };

    return (
        <form onSubmit={start} className="flex flex-col gap-4">
            {showOrganization && (
                <div className="grid max-w-[360px] gap-2">
                    <Label htmlFor="github-organization">
                        GitHub organization
                    </Label>
                    <Input
                        id="github-organization"
                        value={organization}
                        onChange={(event) =>
                            setOrganization(event.target.value)
                        }
                        autoComplete="off"
                        spellCheck={false}
                        placeholder="acme"
                        className="type-mono"
                        autoFocus
                    />
                    <InputError message={errors.organization} />
                </div>
            )}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <Button type="submit" size="lg" disabled={processing}>
                    {processing ? (
                        <Spinner />
                    ) : (
                        <Logo kind="github" size={20} decorative />
                    )}
                    Create the app on GitHub
                </Button>
                {!showOrganization && (
                    <button
                        type="button"
                        className="type-small text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        onClick={() => setShowOrganization(true)}
                    >
                        For an organization?
                    </button>
                )}
            </div>
            <InputError message={errors.githubUrl ?? errors.github} />
        </form>
    );
}

function githubView(
    data: Onboarding,
    step: Step,
    manifest: App.Data.Git.ManifestRedirectData | null,
    unreachableWebhookUrl: string | null,
): StepView {
    if (step.status === 'done' && data.gitConnection && data.gitProvider) {
        return {
            title: 'Deploy on every push',
            line: data.gitConnection,
            aside: <Logo kind={data.gitProvider} size={32} decorative />,
            body: (
                <div>
                    <Button asChild variant="outline">
                        <Link href={gitSettings()}>Git settings</Link>
                    </Button>
                </div>
            ),
        };
    }

    if (step.status === 'done') {
        return {
            title: 'Deploy on every push',
            line: data.githubAccount ? (
                <MetaLine>
                    {data.githubAccount}
                    {plural(
                        data.githubRepositories,
                        'repository',
                        'repositories',
                    )}
                </MetaLine>
            ) : (
                (data.githubAppName ?? undefined)
            ),
            aside: <Logo kind="github" size={32} decorative />,
            body: (
                <div className="flex flex-wrap gap-2">
                    {data.githubInstallUrl && (
                        <Button asChild variant="outline">
                            <a href={data.githubInstallUrl}>
                                Choose repositories on GitHub
                            </a>
                        </Button>
                    )}
                    <Button asChild variant="ghost">
                        <Link href={gitSettings()}>Git settings</Link>
                    </Button>
                </div>
            ),
        };
    }

    const installOnly = data.githubAppName !== null;

    return {
        title: 'Deploy on every push',
        line:
            step.status === 'skipped'
                ? 'Pushes aren’t deployed yet. Connect GitHub, GitLab or Gitea any time.'
                : installOnly
                  ? 'Install the GitHub App on the repositories to deploy.'
                  : 'Connect GitHub, GitLab or Gitea so each push deploys right away.',
        aside: <Logo kind="github" size={32} decorative />,
        body: (
            <>
                {!data.canConnectGitHub ? (
                    <div>
                        <Button asChild variant="outline">
                            <Link href={gitSettings()}>Open Git settings</Link>
                        </Button>
                    </div>
                ) : (
                    <div className="flex flex-col gap-4">
                        {unreachableWebhookUrl !== null && !installOnly && (
                            <WebhookReachabilityNote
                                webhookUrl={unreachableWebhookUrl}
                            />
                        )}
                        <GitHubSetupSteps
                            appName={data.githubAppName}
                            installUrl={data.githubInstallUrl}
                            createAction={
                                manifest !== null ? (
                                    <ManifestRedirect manifest={manifest} />
                                ) : (
                                    <GitHubConnect />
                                )
                            }
                        />
                        <p className="type-small text-muted-foreground">
                            Your code is on GitLab or Gitea?{' '}
                            <Link
                                href={gitSettings()}
                                className="text-foreground underline underline-offset-4"
                            >
                                Connect it in Git settings
                            </Link>
                        </p>
                    </div>
                )}
                <SkipLink step={step} />
            </>
        ),
    };
}

function DomainBody({ data, step }: { data: Onboarding; step: Step }) {
    const besideProxy = data.besideProxy && !data.dnsProvider && (
        <Callout tone="warning" title="Add your DNS provider">
            launchroom runs beside your old proxy, which holds ports 80 and 443.
            Until you switch, certificates can only come through your DNS
            provider, so your apps and this dashboard have them ready on the day
            you switch.
            <Link
                href={ingressSettings().url}
                className="w-fit text-foreground underline underline-offset-4"
            >
                Set up a DNS provider
            </Link>
        </Callout>
    );

    return (
        <>
            {besideProxy}
            <DomainPicker data={data} step={step} />
        </>
    );
}

function DomainPicker({ data, step }: { data: Onboarding; step: Step }) {
    return (
        <AppsDomainPicker
            domain={data.appsDomain}
            addresses={
                data.edgeAddresses.length > 0
                    ? data.edgeAddresses
                    : data.serverAddress
                      ? [data.serverAddress]
                      : []
            }
            freeWildcard={data.freeWildcard}
            dashboardHost={data.dashboardHost}
            usingFree={step.status === 'skipped'}
            freeAction={
                data.besideProxy ? null : (
                    <Button onClick={() => update({ skip: 'domain' })}>
                        Use free addresses
                    </Button>
                )
            }
            mode="onboarding"
            done={step.status === 'done'}
            footer={step.status === 'pending' ? <SkipLink step={step} /> : null}
        />
    );
}

function domainView(data: Onboarding, step: Step): StepView {
    const free = data.freeWildcard?.replace(/^\*\./, 'web.');
    const body = <DomainBody data={data} step={step} />;

    if (step.status === 'done') {
        return {
            title: 'Use your own domain',
            line:
                data.appsDomainVerified === null ? (
                    `Apps get addresses under ${data.appsDomain}`
                ) : (
                    <MetaLine>
                        {`Apps get addresses under ${data.appsDomain}`}
                        {data.appsDomainVerified
                            ? 'DNS verified'
                            : 'DNS not verified yet'}
                    </MetaLine>
                ),
            body,
        };
    }

    if (step.status === 'skipped') {
        return {
            title: 'Use your own domain',
            line: free
                ? `Apps use free addresses for now, like ${free}`
                : 'Apps use free addresses for now.',
            body,
        };
    }

    return {
        title: 'Use your own domain',
        line: data.appsDomain
            ? 'Create the DNS record, then continue once it reaches your server.'
            : 'Apps get addresses under a domain you own, like web.apps.example.com.',
        body,
    };
}

const frameworks = ['nextjs', 'laravel', 'node', 'python', 'docker'] as const;

/** What the first deploy is doing now, for "web is building". */
function deployingWord(app: App.Data.Instance.FirstAppData): string {
    const running = app.steps.find((step) => step.status === 'running');

    switch (running?.label) {
        case 'Build':
            return 'building';
        case 'Start':
            return 'starting';
        case 'Health check':
            return 'starting up';
        case 'Route':
            return 'going live';
        default:
            return app.steps.some((step) => step.status === 'succeeded')
                ? 'deploying'
                : 'waiting for a build server';
    }
}

function projectView(data: Onboarding, step: Step): StepView {
    const tiles = (
        <span className="flex gap-1" aria-hidden="true">
            {frameworks.slice(0, 3).map((kind) => (
                <Logo key={kind} kind={kind} size={32} decorative />
            ))}
        </span>
    );
    const app = data.firstApp;

    if (step.status === 'done' && app) {
        const url = app.hostname ? `https://${app.hostname}` : null;

        return {
            title: 'Deploy your first app',
            // Plain text: the collapsed row is a button (links go in the body).
            line: app.hostname ? (
                <span className="type-mono-small">{app.hostname}</span>
            ) : (
                `${app.serviceName} in ${app.projectName}`
            ),
            aside: <Logo kind={app.logo} size={32} decorative />,
            body: (
                <div className="flex flex-wrap gap-2">
                    {url && (
                        <Button asChild>
                            <a href={url} target="_blank" rel="noreferrer">
                                Open {app.hostname}
                                <ArrowUpRight aria-hidden="true" />
                            </a>
                        </Button>
                    )}
                    <Button asChild variant="outline">
                        <Link
                            href={projectCanvas([
                                app.projectId,
                                app.environmentId,
                            ])}
                        >
                            Open {app.projectName}
                        </Link>
                    </Button>
                </div>
            ),
        };
    }

    if (app?.state === 'deploying') {
        return {
            title: 'Deploy your first app',
            line: (
                <span>
                    {app.serviceName} is {deployingWord(app)},{' '}
                    <Elapsed since={app.startedAt} />
                </span>
            ),
            aside: <Logo kind={app.logo} size={32} decorative />,
            body: (
                <div className="flex flex-wrap gap-2">
                    {app.deploymentId && (
                        <Button asChild>
                            <Link
                                href={deploymentShow({
                                    project: app.projectId,
                                    environment: app.environmentId,
                                    deployment: app.deploymentId,
                                })}
                            >
                                View deployment
                            </Link>
                        </Button>
                    )}
                    <Button asChild variant="outline">
                        <Link
                            href={projectCanvas([
                                app.projectId,
                                app.environmentId,
                            ])}
                        >
                            Open {app.projectName}
                        </Link>
                    </Button>
                </div>
            ),
        };
    }

    const blocked = needsServer(data.serverReadiness)
        ? noServerReason(data.serverReadiness!)
        : null;

    return {
        title: 'Deploy your first app',
        line: 'A public repository, a template or a Docker image. It gets a free address right away.',
        aside: tiles,
        body: (
            <>
                <div className="flex flex-wrap gap-2" aria-hidden="true">
                    {frameworks.map((kind) => (
                        <Logo key={kind} kind={kind} size={44} decorative />
                    ))}
                </div>
                {data.canCreateProject ? (
                    <div className="flex flex-col gap-2">
                        <div className="flex flex-wrap gap-2">
                            {blocked ? (
                                <Button size="lg" disabled>
                                    New project
                                </Button>
                            ) : (
                                <Button asChild size="lg">
                                    <Link href={importProject()}>
                                        New project
                                    </Link>
                                </Button>
                            )}
                            <Button asChild size="lg" variant="outline">
                                <Link href={templatesRoute()}>
                                    Browse templates
                                </Link>
                            </Button>
                        </div>
                        {blocked && (
                            <p className="type-small text-muted-foreground">
                                {blocked}
                            </p>
                        )}
                        <ImportEntryRow className="-ml-1 self-start" />
                    </div>
                ) : (
                    <p className="type-small text-muted-foreground">
                        Ask a team admin to create the first project.
                    </p>
                )}
            </>
        ),
    };
}

function backupsView(
    data: Onboarding,
    step: Step,
    onContinue: () => void,
): StepView {
    return {
        title:
            data.updates === null
                ? 'Set up backups'
                : 'Set up backups and updates',
        line: backupsLine(data, step.status),
        body: (
            <>
                <BackupsStep data={data} onContinue={onContinue} />
                {!backupsReady(data) && (
                    <SkipLink step={step} label="Not now" />
                )}
            </>
        ),
    };
}

function alertsView(
    data: Onboarding,
    step: Step,
    onContinue: () => void,
): StepView {
    const channels = data.alerts.channels.filter((channel) => channel.enabled);
    const more = channels.length - 1;

    return {
        title: 'Get alerts about problems',
        line:
            step.status === 'done'
                ? `Sent to ${channels[0]?.name ?? 'your channel'}${more > 0 ? ` and ${more} more` : ''}.`
                : step.status === 'skipped'
                  ? 'Problems only show in the dashboard for now.'
                  : 'Failed deploys, full disks and offline servers, by email or in your chat.',
        body: (
            <>
                <AlertsStep
                    alerts={data.alerts}
                    done={step.status === 'done'}
                    onContinue={onContinue}
                />
                <SkipLink step={step} label="Not now" />
            </>
        ),
    };
}

const ICONS: Record<StepId, LucideIcon> = {
    server: Server,
    project: Rocket,
    domain: Globe,
    github: GitBranch,
    backups: DatabaseBackup,
    alerts: Bell,
};

/** The first app comes first; the rest is one group that can wait (D181). */
const FIRST: StepId[] = ['server', 'project'];

/** Steps with something to read once they are done: Continue closes them. */
const STAY_OPEN: StepId[] = ['backups', 'alerts'];

type GetStartedProps = {
    onboarding: Onboarding;
    githubManifest?: App.Data.Git.ManifestRedirectData | null;
    githubWebhookUrl?: string;
    githubWebhookReachable?: boolean;
};

/**
 * Get started (flows §1, direction §9.12, U07, D181): the hero with a
 * progress ring, the server and the first app as cards, then the optional
 * steps as rows of one card (your own domain, deploys on every push,
 * backups with automatic updates, alerts); only the current one open. Rows
 * are titled by the action, their line says where it stands. The ring
 * counts done steps only; skipped ones stay optional (D109). With nothing
 * left, the page says what launchroom does by itself from now on. A team
 * owner's checklist (U06) leaves out the platform domain and updates. The
 * page adds the live refresh and the top bar; the design gallery renders
 * this with samples.
 */
export function GetStarted({
    onboarding,
    githubManifest = null,
    githubWebhookUrl = '',
    githubWebhookReachable = true,
}: GetStartedProps) {
    const { progress, steps, alerts, updates } = onboarding;
    const current = steps.find((step) => step.status === 'pending')?.id ?? null;
    const [openId, setOpenId] = useState<StepId | null>(
        githubManifest !== null ? 'github' : current,
    );
    // When a step completes, the next one opens. Saving the domain doesn't
    // complete its step (Continue after the DNS check does), so the records
    // and the check stay in view.
    const [seenCurrent, setSeenCurrent] = useState(current);
    const [startedSettled] = useState(progress.settled);
    const status = (id: StepId) =>
        steps.find((step) => step.id === id)?.status ?? null;
    const reading =
        openId !== null &&
        STAY_OPEN.includes(openId) &&
        status(openId) === 'done';

    if (current !== seenCurrent) {
        setSeenCurrent(current);

        if (!reading) {
            setOpenId(current);
        }
    }

    // The last step's result stays readable before the end state replaces it.
    const settled = progress.settled && (startedSettled || !reading);
    const advance = () => setOpenId(current);
    const continueBackups = () => {
        if (updates && !updates.autoUpdate && status('backups') !== 'done') {
            update({ manualUpdates: true });
        }

        // Still the current step until the answer arrives: it then advances.
        setOpenId(current === 'backups' ? null : current);
    };

    const views: Record<StepId, (step: Step) => StepView> = {
        server: (step) => serverView(onboarding, step),
        project: (step) => projectView(onboarding, step),
        domain: (step) => domainView(onboarding, step),
        github: (step) =>
            githubView(
                onboarding,
                step,
                githubManifest,
                githubWebhookReachable ? null : githubWebhookUrl,
            ),
        backups: (step) => backupsView(onboarding, step, continueBackups),
        alerts: (step) => alertsView(onboarding, step, advance),
    };

    const card = (step: Step, grouped: boolean) => {
        const view = views[step.id](step);

        return (
            <StepCard
                key={step.id}
                id={step.id}
                status={step.status as GuidedStepStatus}
                number={steps.indexOf(step) + 1}
                icon={ICONS[step.id]}
                grouped={grouped}
                title={view.title}
                line={view.line}
                aside={view.aside}
                open={openId === step.id}
                onOpen={() => setOpenId(step.id)}
                onClose={grouped ? () => setOpenId(null) : undefined}
            >
                {view.body}
            </StepCard>
        );
    };

    const first = steps.filter((step) => FIRST.includes(step.id));
    const firstDone = first.every((step) => step.status === 'done');
    // Settled: what is done moves into the end state, what was skipped
    // stays as rows with its action (PRJ-7).
    const optional = steps.filter(
        (step) =>
            !FIRST.includes(step.id) &&
            (!settled || step.status === 'skipped' || step.id === openId),
    );
    const showTwoFactor = firstDone && onboarding.recommendTwoFactor;
    const showUpdates =
        settled &&
        updates !== null &&
        updates.canAutoUpdate &&
        !updates.autoUpdate &&
        openId !== 'backups' &&
        status('backups') === 'done';
    const showMonitor =
        settled &&
        openId !== 'alerts' &&
        alerts.outage !== null &&
        alerts.outage.outsideServerName === null;

    return (
        <>
            <OnboardingHero
                progress={progress}
                projectPending={status('project') === 'pending'}
                // What stands before something runs, not the extras (U07).
                untilFirstApp={
                    first.filter((step) => step.status === 'pending').length
                }
                serverName={onboarding.server?.name}
            />

            <DownServers
                servers={onboarding.downServers}
                count={onboarding.downServerCount}
            />

            {settled ? (
                <RunningAutomatically data={onboarding} />
            ) : firstDone ? (
                <StepGroup>{first.map((step) => card(step, true))}</StepGroup>
            ) : (
                <ol className="flex flex-col gap-3">
                    {first.map((step) => card(step, false))}
                </ol>
            )}

            {!settled && onboarding.smallServerHint && (
                <SmallServerHint hint={onboarding.smallServerHint} />
            )}

            {(optional.length > 0 ||
                showTwoFactor ||
                showUpdates ||
                showMonitor) && (
                <StepGroup
                    title={
                        onboarding.besideProxy && status('domain') !== 'done'
                            ? 'Next setup'
                            : 'Optional setup'
                    }
                    description={
                        settled
                            ? undefined
                            : firstDone
                              ? 'Skip what you don’t need. All of it is also in Settings.'
                              : 'All of this can wait until your first app is live.'
                    }
                >
                    {optional.map((step) => card(step, true))}
                    {showUpdates && (
                        <li>
                            <AutoUpdateRow
                                preferences={updates}
                                className="[&>div:first-child]:gap-4"
                                media={
                                    <span className="flex size-8 items-center justify-center rounded-full border text-muted-foreground">
                                        <CircleArrowUp
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                    </span>
                                }
                            />
                        </li>
                    )}
                    {showMonitor && alerts.outage && (
                        <li>
                            <OutsideMonitor outage={alerts.outage} grouped />
                        </li>
                    )}
                    {showTwoFactor && (
                        <TwoFactorRecommendation scope={onboarding.scope} />
                    )}
                </StepGroup>
            )}

            {settled && (
                <WhatsNext
                    next={onboarding.whatsNext}
                    firstApp={onboarding.firstApp}
                />
            )}
        </>
    );
}
