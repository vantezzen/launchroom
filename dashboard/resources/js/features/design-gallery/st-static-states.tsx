import { ReactFlow, ReactFlowProvider } from '@xyflow/react';
import type { Node } from '@xyflow/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import {
    NodeActionsContext,
    ServiceNode,
} from '@/features/canvas/service-node';
import type { NodeActions } from '@/features/canvas/service-node';
import { OverviewCard } from '@/features/deployments/overview-card';
import { StaticLogs } from '@/features/service-panel/static-logs';
import { StaticRuntimeCard } from '@/features/service-settings/build-section';
import { HibernationSettingsView } from '@/features/service-settings/hibernation-section';
import '@/features/canvas/canvas.css';

/**
 * D149: static sites served by the edge. The canvas node ("Static", 0 MB,
 * served by the edge) next to a container, Settings → Build's line with
 * "Run as a container" (served, turned off, kept for a Caddyfile), the
 * deployment overview with its files, the Logs tab and Hibernation of a
 * static site. Sample data; nothing posts.
 */

export const title = 'Static sites served by the edge';

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

const capabilities = {
    web: true,
    built: true,
    stateful: false,
    listens: true,
    ownsVolumes: true,
    canMountSharedVolume: true,
    deploysNewVersions: true,
} as App.Data.Canvas.ServiceCapabilitiesData;

function node(
    overrides: Partial<App.Data.Canvas.CanvasNodeData>,
): App.Data.Canvas.CanvasNodeData {
    return {
        id: 'svc_site',
        instanceId: 'ins_site',
        name: 'site',
        slug: 'site',
        kind: 'app',
        capabilities,
        logo: 'vite',
        subtitle: 'acme/marketing',
        status: {
            state: 'active',
            reason: 'live',
            label: 'Live',
            since: minutesAgo(42),
            deploymentId: null,
            detail: null,
            cause: null,
            remedy: null,
            storageId: null,
        },
        domain: 'acme.com',
        privateAddress: null,
        replicas: 1,
        volume: null,
        disk: null,
        server: null,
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
        servedByEdge: true,
        storage: null,
        external: null,
        ...overrides,
    };
}

const NODES: Node[] = [
    node({}),
    node({
        id: 'svc_api',
        name: 'api',
        slug: 'api',
        logo: 'node',
        subtitle: 'acme/api',
        domain: 'api.acme.com',
        privateAddress: 'http://api:3000',
        server: 'fra-1',
        servedByEdge: false,
    }),
].map((data, index) => ({
    id: data.id,
    type: 'service',
    position: { x: index * 300, y: 0 },
    data: { ...data, connectable: false },
    draggable: false,
}));

const actions: NodeActions = {
    openService: () => undefined,
    openMenu: () => undefined,
    canConsole: false,
    backupsHref: () => '#',
};

const nodeTypes = { service: ServiceNode };

function SampleCanvas() {
    return (
        <div className="h-64 w-full max-w-[640px] overflow-hidden rounded-xl border bg-background">
            <NodeActionsContext.Provider value={actions}>
                <ReactFlow
                    nodes={NODES}
                    edges={[]}
                    nodeTypes={nodeTypes}
                    fitView
                    fitViewOptions={{ padding: 0.2 }}
                    proOptions={{ hideAttribution: true }}
                    nodesConnectable={false}
                    panOnDrag={false}
                    zoomOnScroll={false}
                />
            </NodeActionsContext.Provider>
        </div>
    );
}

function Runtime({
    runtime,
    container,
}: {
    runtime: App.Data.Canvas.StaticRuntimeSettingData;
    container: boolean;
}) {
    const [value, setValue] = useState(container);

    return (
        <StaticRuntimeCard
            runtime={runtime}
            container={value}
            canUpdate
            onChange={setValue}
        />
    );
}

const detail = {
    deployment: {
        id: 'dpl_01JD8ZQ7X3',
        status: 'active',
        statusLabel: 'Live',
        trigger: 'push',
        projectId: 'prj_gallery',
        serviceId: 'svc_site',
        serviceName: 'site',
        serviceSlug: 'site',
        environmentId: 'env_gallery',
        environmentName: 'production',
        gitRef: 'refs/heads/main',
        commitSha: '3b7d5e1c9a0f4e2d8b6a1c3e5f7a9b0c2d4e6f80',
        commitMessage: 'feat: pricing page',
        commitAuthor: 'mara',
        actorName: 'Mara',
        failureClass: null,
        failureSummary: null,
        isActive: true,
        urls: ['https://acme.com'],
        queuedAt: minutesAgo(9),
        startedAt: minutesAgo(9),
        finishedAt: minutesAgo(8),
        durationSeconds: 48,
        rollbackOfId: null,
        canRollback: false,
        commitAuthorAvatarUrl: null,
        stopped: null,
        rollbackReason: null,
        probationUntil: null,
        title: null,
        rolledBackBecause: null,
        preview: null,
    },
    projectName: 'acme',
    revision: 7,
    steps: [],
    failure: null,
    config: [],
    env: [],
    canRedeploy: true,
    canCancel: false,
    canPromote: false,
    failureExplanation: null,
    buildHistory: [],
    logo: 'vite',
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
    older: null,
    checks: null,
    canSkipChecks: false,
    securityPatches: [],
    missingParts: [],
    servedByEdge: { files: 42, bytes: 1_843_200 },
    undo: null,
} as unknown as App.Data.Deployments.DeploymentDetailData;

const hibernation = {
    preview: null,
    eligibility: {
        general: {
            code: 'static_site',
            text: 'Served by the edge, so there is nothing to wake.',
            fix: null,
        },
    },
} as unknown as Parameters<typeof HibernationSettingsView>[0]['data'];

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <span className="type-small text-muted-foreground">{label}</span>
            {children}
        </div>
    );
}

export default function StStaticStates() {
    return (
        <ReactFlowProvider>
            <div className="flex flex-col gap-8">
                <State label="Canvas: a static site next to a container">
                    <SampleCanvas />
                </State>
                <State label="Build: served by the edge">
                    <div className="max-w-2xl">
                        <Runtime
                            runtime={{
                                servedByEdge: true,
                                line: 'Served by the edge from the build’s files. It uses no memory and has nothing to wake.',
                                switchable: true,
                            }}
                            container={false}
                        />
                    </div>
                </State>
                <State label="Build: Run as a container is on">
                    <div className="max-w-2xl">
                        <Runtime
                            runtime={{
                                servedByEdge: false,
                                line: 'Runs as a container because Run as a container is on.',
                                switchable: true,
                            }}
                            container
                        />
                    </div>
                </State>
                <State label="Build: kept for its own Caddyfile">
                    <div className="max-w-2xl">
                        <Runtime
                            runtime={{
                                servedByEdge: false,
                                line: 'Runs as a container because the repository has its own Caddyfile.',
                                switchable: false,
                            }}
                            container={false}
                        />
                    </div>
                </State>
                <State label="Deployment: served by the edge">
                    <div className="max-w-4xl">
                        <OverviewCard
                            detail={detail}
                            environmentName="production"
                        />
                    </div>
                </State>
                <State label="Logs of a static site">
                    <div className="max-w-xl rounded-xl border bg-background">
                        <StaticLogs analyticsHref="#" />
                    </div>
                </State>
                <State label="Hibernation of a static site">
                    <div className="max-w-2xl">
                        <HibernationSettingsView
                            data={hibernation}
                            name="site"
                            host="acme.com"
                            route={['prj_gallery', 'env_gallery', 'svc_site']}
                            saving={false}
                            save={async () => undefined}
                            refresh={() => undefined}
                            navigate={() => undefined}
                        />
                    </div>
                </State>
            </div>
        </ReactFlowProvider>
    );
}
