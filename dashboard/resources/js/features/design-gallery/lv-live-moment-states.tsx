import { ReactFlow, ReactFlowProvider } from '@xyflow/react';
import type { Node } from '@xyflow/react';
import {
    ArrowUpRight,
    ChevronDown,
    ChevronUp,
    RefreshCw,
    RotateCcw,
    ScrollText,
} from 'lucide-react';
import { CircleCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Logo } from '@/components/logo';
import { MetaLine } from '@/components/patterns/meta-line';
import { PageHeader } from '@/components/patterns/page';
import { Button } from '@/components/ui/button';
import {
    NodeActionsContext,
    ServiceNode,
} from '@/features/canvas/service-node';
import type { NodeActions } from '@/features/canvas/service-node';
import { OverviewCard } from '@/features/deployments/overview-card';
import {
    DeployingCard,
    FailedCard,
} from '@/features/projects/first-deployment';
import { YoureLive } from '@/features/projects/live-moment';
import '@/features/canvas/canvas.css';

/**
 * D166 wave B: the live moment. "Site is live" in each picture state
 * (waiting, a picture, icon and title, nothing), the "is live" toast with
 * Visit first, the deployment page's header and overview of a live site,
 * and a canvas node going live (status cross-fade, a check that draws
 * once). Sample data; nothing posts.
 */

export const title = 'The live moment';

type Moment = App.Data.LiveMoment.LiveMomentData;
type FirstDeployment = App.Data.LiveMoment.FirstDeploymentData;
type Preview = App.Data.SitePreviews.SitePreviewData;

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

const page = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="1440" height="900" viewBox="0 0 1440 900"><rect width="1440" height="900" fill="#fafaf9"/><rect width="1440" height="72" fill="#fff"/><circle cx="72" cy="36" r="14" fill="#ea580c"/><rect x="100" y="28" width="120" height="16" rx="8" fill="#1c1917"/><rect x="980" y="28" width="80" height="16" rx="8" fill="#a8a29e"/><rect x="1080" y="28" width="80" height="16" rx="8" fill="#a8a29e"/><rect x="1200" y="20" width="168" height="32" rx="16" fill="#ea580c"/><text x="120" y="300" font-family="Georgia,serif" font-size="88" fill="#1c1917">Fresh coffee</text><rect x="120" y="360" width="620" height="20" rx="10" fill="#a8a29e"/><rect x="120" y="396" width="520" height="20" rx="10" fill="#d6d3d1"/><rect x="120" y="470" width="200" height="56" rx="28" fill="#ea580c"/><rect x="820" y="180" width="500" height="560" rx="24" fill="#ea580c" opacity="0.18"/><rect x="880" y="240" width="380" height="440" rx="16" fill="#ea580c" opacity="0.35"/></svg>',
)}`;

const icon = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#0f766e"/><path d="M18 40V24l14 10 14-10v16" stroke="#fff" stroke-width="5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>',
)}`;

const host = 'shop-production.203-0-113-7.sslip.io';

const preview = (overrides: Partial<Preview>): Preview => ({
    pending: false,
    source: null,
    host,
    imageUrl: null,
    width: null,
    height: null,
    iconUrl: null,
    title: null,
    reason: null,
    takenAt: minutesAgo(1),
    ...overrides,
});

const base: Moment = {
    deploymentId: 'dpl_01JD8ZQ7X3',
    projectId: 'prj_gallery',
    projectName: 'shop',
    environmentId: 'env_gallery',
    serviceId: 'svc_web',
    serviceName: 'web',
    logo: 'nextjs',
    reason: 'project',
    host,
    wentLiveAt: minutesAgo(1),
    tookSeconds: 72,
    preview: null,
    previewsOn: true,
    alsoLive: [],
    hasCustomDomain: false,
    suggestGit: true,
    hasBackupStorage: false,
    reachable: true,
    firstStep: null,
};

const MOMENTS: { label: string; moment: Moment }[] = [
    {
        label: 'Waiting for the picture (the first minute)',
        moment: base,
    },
    {
        label: 'A picture of the page',
        moment: {
            ...base,
            preview: preview({
                source: 'capture',
                imageUrl: page,
                width: 2880,
                height: 1800,
            }),
            hasBackupStorage: true,
        },
    },
    {
        label: 'Icon and title (a template, two services)',
        moment: {
            ...base,
            reason: 'template',
            serviceName: 'umami',
            alsoLive: ['worker'],
            tookSeconds: 41,
            host: 'stats.acme.com',
            hasCustomDomain: true,
            suggestGit: false,
            preview: preview({
                host: 'stats.acme.com',
                source: 'icon',
                iconUrl: icon,
                title: 'Umami',
            }),
        },
    },
    {
        label: 'A template with a first step',
        moment: {
            ...base,
            reason: 'template',
            serviceName: 'pocketbase',
            logo: 'pocketbase',
            previewsOn: false,
            suggestGit: false,
            firstStep: {
                title: 'Create your admin account',
                text: 'The first start printed a link that creates the superuser. Open it with your address in place of http://0.0.0.0:8090.',
                open: 'logs',
            },
        },
    },
    {
        label: 'Only a domain without a DNS record',
        moment: {
            ...base,
            host: 'shop.acme.com',
            hasCustomDomain: true,
            reachable: false,
            suggestGit: false,
        },
    },
    {
        label: 'Nothing to show (site previews off)',
        moment: {
            ...base,
            reason: 'import',
            serviceName: 'api',
            previewsOn: false,
            hasCustomDomain: true,
            suggestGit: false,
            hasBackupStorage: true,
        },
    },
];

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

/** "Site is live" over a strip of canvas, as it floats on the project. */
function OnCanvas({ moment }: { moment: Moment }) {
    const [closed, setClosed] = useState(false);

    return (
        <div className="relative h-[640px] overflow-hidden rounded-xl border bg-(--recessed)">
            {closed ? (
                <div className="flex h-full items-center justify-center">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setClosed(false)}
                    >
                        Show again
                    </Button>
                </div>
            ) : (
                <YoureLive
                    moment={moment}
                    onDismiss={() => setClosed(true)}
                    placement="canvas"
                    className="!right-auto !left-4 sm:!right-4 sm:!left-auto"
                />
            )}
        </div>
    );
}

/** The first deployment's card, as it floats on the project (D185). */
function FirstOnCanvas({ deployment }: { deployment: FirstDeployment }) {
    const [closed, setClosed] = useState(false);
    const close = () => setClosed(true);
    const className = '!right-auto !left-4 sm:!right-4 sm:!left-auto';

    return (
        <div className="relative h-[520px] overflow-hidden rounded-xl border bg-(--recessed)">
            {closed ? (
                <div className="flex h-full items-center justify-center">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setClosed(false)}
                    >
                        Show again
                    </Button>
                </div>
            ) : deployment.state === 'failed' ? (
                <FailedCard
                    deployment={deployment}
                    canDeploy
                    onRetry={close}
                    onClose={close}
                    className={className}
                />
            ) : (
                <DeployingCard
                    deployment={deployment}
                    onCancel={close}
                    onClose={close}
                    className={className}
                />
            )}
        </div>
    );
}

/** The toast as it draws (sonner's markup is portalled; this is its look). */
function ToastSample() {
    return (
        <div className="flex w-[356px] max-w-full items-center gap-2.5 rounded-xl border bg-popover px-4 py-3 text-popover-foreground shadow-float">
            <CircleCheck
                aria-hidden="true"
                className="size-4 shrink-0 text-status-ok"
            />
            <span className="flex-1 truncate type-body font-medium">
                web is live
            </span>
            <button
                type="button"
                className="h-7 rounded-md bg-hover px-2.5 text-[13px] font-medium"
            >
                Details
            </button>
            <button
                type="button"
                className="h-7 rounded-md bg-primary px-2.5 text-[13px] font-medium text-primary-foreground"
            >
                Visit
            </button>
        </div>
    );
}

const detail = {
    deployment: {
        id: 'dpl_01JD8ZQ7X3',
        status: 'active',
        statusLabel: 'Live',
        trigger: 'push',
        projectId: 'prj_gallery',
        serviceId: 'svc_web',
        serviceName: 'web',
        serviceSlug: 'web',
        environmentId: 'env_gallery',
        environmentName: 'production',
        gitRef: 'refs/heads/main',
        commitSha: '3b7d5e1c9a0f4e2d8b6a1c3e5f7a9b0c2d4e6f80',
        commitMessage: 'Add the autumn blend',
        commitAuthor: 'mara',
        actorName: 'Mara',
        failureClass: null,
        failureSummary: null,
        isActive: true,
        urls: ['https://shop.acme.com', `https://${host}`],
        queuedAt: minutesAgo(9),
        startedAt: minutesAgo(9),
        finishedAt: minutesAgo(8),
        durationSeconds: 72,
        rollbackOfId: null,
        canRollback: false,
        commitAuthorAvatarUrl: null,
        stopped: null,
        rollbackReason: null,
        probationUntil: null,
        title: null,
        rolledBackBecause: null,
        preview: preview({
            host: 'shop.acme.com',
            source: 'capture',
            imageUrl: page,
            width: 2880,
            height: 1800,
        }),
    },
    projectName: 'shop',
    revision: 12,
    steps: [],
    failure: null,
    config: [],
    env: [],
    canRedeploy: true,
    canCancel: false,
    canPromote: false,
    failureExplanation: null,
    buildHistory: [],
    logo: 'nextjs',
    builtOn: 'fra-1',
    serving: null,
    previous: null,
    compareUrl: null,
    configErrors: null,
    buildServer: null,
    servers: [],
    supersededBy: null,
    expectsRelease: false,
    newer: null,
    older: { id: 'dpl_01JD8ZQ7X2' },
    checks: null,
    canSkipChecks: false,
    securityPatches: [],
    missingParts: [],
    servedByEdge: null,
    undo: null,
} as unknown as App.Data.Deployments.DeploymentDetailData;

const step = (
    label: string,
    status: App.Data.Instance.FirstAppStepData['status'],
    from: number | null = null,
    to: number | null = null,
): App.Data.Instance.FirstAppStepData => ({
    label,
    status,
    startedAt: from === null ? null : secondsAgo(from),
    finishedAt: to === null ? null : secondsAgo(to),
});

const secondsAgo = (seconds: number): string =>
    new Date(Date.now() - seconds * 1000).toISOString();

const deploying: FirstDeployment = {
    state: 'deploying',
    projectId: 'prj_gallery',
    environmentId: 'env_gallery',
    serviceId: 'svc_web',
    serviceName: 'web',
    deploymentId: 'dpl_01JD8ZQ7X3',
    steps: [
        step('Build', 'running', 38),
        step('Start', 'pending'),
        step('Health check', 'pending'),
        step('Route', 'pending'),
    ],
    startedAt: secondsAgo(38),
    finishedAt: null,
    lastLine: '✓ 214 modules transformed',
    host,
    services: [],
    canCancel: true,
    failure: null,
    failureLogs: null,
};

const FIRST_DEPLOYMENTS: { label: string; deployment: FirstDeployment }[] = [
    { label: 'First deployment, building', deployment: deploying },
    {
        label: 'Several apps, waiting for a database image',
        deployment: {
            ...deploying,
            steps: [
                step('Build', 'succeeded', 96, 20),
                step('Start', 'running', 20),
                step('Health check', 'pending'),
                step('Route', 'pending'),
            ],
            startedAt: secondsAgo(98),
            lastLine: 'Waiting for postgres to start',
            canCancel: false,
            services: [
                {
                    id: 'svc_api',
                    name: 'api',
                    logo: 'nodejs',
                    deploymentId: 'dpl_api',
                    state: 'live',
                    step: null,
                },
                {
                    id: 'svc_pg',
                    name: 'postgres',
                    logo: 'postgres',
                    deploymentId: 'dpl_pg',
                    state: 'deploying',
                    step: 'Health check',
                },
            ],
        },
    },
    {
        label: 'Build failed',
        deployment: {
            ...deploying,
            state: 'failed',
            steps: [
                step('Build', 'failed', 60, 39),
                step('Start', 'pending'),
                step('Health check', 'pending'),
                step('Route', 'pending'),
            ],
            startedAt: secondsAgo(60),
            finishedAt: secondsAgo(39),
            lastLine: null,
            canCancel: false,
            failure: {
                ...detail,
                deployment: { ...detail.deployment, status: 'failed' },
                steps: [
                    {
                        name: 'build',
                        label: 'Build',
                        status: 'failed',
                        startedAt: secondsAgo(60),
                        finishedAt: secondsAgo(39),
                        durationSeconds: 21,
                        error: null,
                    },
                ],
                failure: {
                    class: 'build_error',
                    title: 'Build failed',
                    message: 'exit code: 1',
                    hint: '',
                    docs: null,
                },
                failureExplanation: {
                    key: 'pnpm_lockfile',
                    title: 'The lockfile doesn’t match package.json',
                    cause: 'package.json changed without pnpm-lock.yaml.',
                    fix: 'Run pnpm install locally, commit the lockfile and push. The push deploys again.',
                    action: null,
                    params: {},
                    secrets: [],
                    answer: null,
                    memory: null,
                    docs: null,
                },
            } as unknown as App.Data.Deployments.DeploymentDetailData,
            failureLogs: {
                lines: [
                    'Installing dependencies with pnpm 9.12',
                    'ERROR: ERR_PNPM_OUTDATED_LOCKFILE Cannot install with "frozen-lockfile"',
                ].map((text, index) => ({
                    number: index + 1,
                    time: secondsAgo(40),
                    stream: 'stderr',
                    text,
                    section: 'build',
                })),
                cursor: 1,
                hasMore: false,
            } as unknown as App.Data.Deployments.LogPageData,
        },
    },
];

function DeploymentHeader() {
    return (
        <div className="flex flex-col gap-6">
            <PageHeader
                media={<Logo kind="nextjs" name="web" size={44} />}
                title="Live on fra-1"
                description={
                    <MetaLine>
                        <span className="font-medium text-foreground">
                            Add the autumn blend
                        </span>
                        <span className="text-foreground">web</span>
                        production
                        <span>Mara pushed 9 minutes ago</span>
                    </MetaLine>
                }
                actions={
                    <>
                        <span className="inline-flex">
                            <Button
                                variant="outline"
                                size="icon"
                                className="rounded-r-none"
                                disabled
                                aria-label="Newer deployment (k)"
                            >
                                <ChevronUp aria-hidden="true" />
                            </Button>
                            <Button
                                variant="outline"
                                size="icon"
                                className="-ml-px rounded-l-none"
                                aria-label="Older deployment (j)"
                            >
                                <ChevronDown aria-hidden="true" />
                            </Button>
                        </span>
                        <Button variant="outline">
                            <ScrollText aria-hidden="true" />
                            Runtime logs
                        </Button>
                        <Button variant="outline">
                            <RefreshCw aria-hidden="true" />
                            Redeploy
                        </Button>
                        <Button asChild className="max-sm:order-first">
                            <a href="#site-previews">
                                Visit
                                <ArrowUpRight aria-hidden="true" />
                            </a>
                        </Button>
                    </>
                }
            />
            <OverviewCard detail={detail} environmentName="production" />
        </div>
    );
}

const actions: NodeActions = {
    openService: () => undefined,
    openMenu: () => undefined,
    canConsole: false,
    backupsHref: () => '#',
};

const nodeTypes = { service: ServiceNode };

const deployingNode: App.Data.Canvas.NodeStatusData = {
    state: 'progress',
    reason: 'deploying',
    label: 'Switching traffic',
    since: minutesAgo(1),
    deploymentId: null,
    detail: null,
    cause: null,
    remedy: null,
} as App.Data.Canvas.NodeStatusData;

const live: App.Data.Canvas.NodeStatusData = {
    ...deployingNode,
    state: 'active',
    reason: 'live',
    label: 'Live',
} as App.Data.Canvas.NodeStatusData;

function goLiveNode(status: App.Data.Canvas.NodeStatusData): Node {
    const data = {
        id: 'svc_web',
        instanceId: 'ins_web',
        name: 'web',
        slug: 'web',
        kind: 'app',
        capabilities: {
            web: true,
            built: true,
            stateful: false,
            listens: true,
            ownsVolumes: true,
            canMountSharedVolume: true,
            deploysNewVersions: true,
        },
        logo: 'nextjs',
        subtitle: 'acme/shop',
        status,
        domain: 'shop.acme.com',
        privateAddress: null,
        replicas: 1,
        volume: null,
        disk: null,
        server: 'fra-1',
        staged: null,
        removed: false,
        enabled: true,
        parentId: null,
        position: null,
        backup: null,
        placementIssue: null,
        openAlerts: [],
        analyticsView: 'traffic',
        stagedSummary: null,
        schedule: null,
        request: null,
        brokenReferences: 0,
        securityUpdates: 0,
        securityFinding: null,
        restoreTestedAt: null,
        firstDeploy: null,
        servedByEdge: false,
        storage: null,
        external: null,
        connectable: false,
    };

    return {
        id: 'svc_web',
        type: 'service',
        position: { x: 0, y: 0 },
        data,
        draggable: false,
    };
}

/** A node going live: plays once when shown, and on Replay. */
function GoLiveCanvas() {
    const [status, setStatus] = useState(deployingNode);
    const [run, setRun] = useState(0);

    useEffect(() => {
        setStatus(deployingNode);
        const timer = window.setTimeout(() => setStatus(live), 900);

        return () => window.clearTimeout(timer);
    }, [run]);

    return (
        <div className="flex flex-col items-start gap-3">
            <div className="h-56 w-full max-w-[420px] overflow-hidden rounded-xl border bg-background">
                <NodeActionsContext.Provider value={actions}>
                    <ReactFlow
                        nodes={[goLiveNode(status)]}
                        edges={[]}
                        nodeTypes={nodeTypes}
                        fitView
                        fitViewOptions={{ padding: 0.35 }}
                        proOptions={{ hideAttribution: true }}
                        nodesConnectable={false}
                        panOnDrag={false}
                        zoomOnScroll={false}
                    />
                </NodeActionsContext.Provider>
            </div>
            <Button
                variant="outline"
                size="sm"
                onClick={() => setRun((value) => value + 1)}
            >
                <RotateCcw aria-hidden="true" />
                Replay
            </Button>
        </div>
    );
}

export default function LvLiveMomentStates() {
    return (
        <ReactFlowProvider>
            <div className="flex flex-col gap-10">
                <div className="grid gap-6 lg:grid-cols-2">
                    {FIRST_DEPLOYMENTS.map(({ label, deployment }) => (
                        <State key={label} label={label}>
                            <FirstOnCanvas deployment={deployment} />
                        </State>
                    ))}
                </div>
                <div className="grid gap-6 lg:grid-cols-2">
                    {MOMENTS.map(({ label, moment }) => (
                        <State key={label} label={label}>
                            <OnCanvas moment={moment} />
                        </State>
                    ))}
                </div>
                <div className="grid gap-6 lg:grid-cols-2">
                    <State label="Every later deploy: the toast, Visit first">
                        <div className="flex flex-col items-start gap-3">
                            <ToastSample />
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    toast.success('web is live', {
                                        duration: 6_000,
                                        action: {
                                            label: 'Visit',
                                            onClick: () => undefined,
                                        },
                                        cancel: {
                                            label: 'Details',
                                            onClick: () => undefined,
                                        },
                                    })
                                }
                            >
                                Show the toast
                            </Button>
                        </div>
                    </State>
                    <State label="Canvas: a node going live">
                        <GoLiveCanvas />
                    </State>
                </div>
                <State label="Deployment page: a live site leads with its picture and Visit">
                    <DeploymentHeader />
                </State>
            </div>
        </ReactFlowProvider>
    );
}
