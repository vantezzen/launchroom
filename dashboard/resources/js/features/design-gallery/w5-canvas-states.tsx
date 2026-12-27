import { ReactFlow, ReactFlowProvider } from '@xyflow/react';
import type { Edge, Node } from '@xyflow/react';
import { useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { AddServiceSheet } from '@/features/add-service/add-service-sheet';
import { openAddService } from '@/features/add-service/store';
import { CanvasContextMenu } from '@/features/canvas/canvas-context-menu';
import { CanvasList } from '@/features/canvas/canvas-list';
import { ConnectionEdge } from '@/features/canvas/connection-edge';
import { GroupFrame } from '@/features/canvas/group-frame';
import { framesFor, groupOf } from '@/features/canvas/groups';
import { NodeContextMenu } from '@/features/canvas/node-context-menu';
import {
    NodeActionsContext,
    ServiceNode,
} from '@/features/canvas/service-node';
import type { NodeActions } from '@/features/canvas/service-node';
import '@/features/canvas/canvas.css';

export const title =
    'Canvas nodes, groups, right click menus and the Add sheet';

const minutesAgo = (minutes: number) =>
    new Date(Date.now() - minutes * 60_000).toISOString();

const capabilities: App.Data.Canvas.ServiceCapabilitiesData = {
    web: true,
    built: true,
    stateful: false,
    listens: true,
    ownsVolumes: true,
    canMountSharedVolume: true,
    deploysNewVersions: true,
};

function node(
    overrides: Partial<App.Data.Canvas.CanvasNodeData>,
): App.Data.Canvas.CanvasNodeData {
    return {
        id: 'svc_web',
        instanceId: 'ins_web',
        name: 'web',
        slug: 'web',
        kind: 'app',
        capabilities,
        logo: 'nextjs',
        subtitle: 'acme/storefront',
        status: {
            state: 'active',
            reason: 'live',
            label: 'Live',
            since: minutesAgo(180),
            deploymentId: null,
            detail: null,
            cause: null,
            remedy: null,
            storageId: null,
        },
        domain: 'web-production.acme.sslip.io',
        privateAddress: 'http://web:3000',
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
        ...overrides,
    };
}

const backup = (
    status: App.Enums.Backups.BackupHealth,
    lastSuccessfulAt: string | null = null,
): App.Data.Backups.ServiceBackupStatusData => ({
    status,
    lastSuccessfulAt,
    nextRunAt: null,
    lastError: null,
});

const database = {
    kind: 'database',
    capabilities: { ...capabilities, web: false, built: false, stateful: true },
    domain: null,
    privateAddress: null,
} as const;

/** The services of the sample canvas, with their spot on it. */
const SAMPLE: { node: App.Data.Canvas.CanvasNodeData; x: number; y: number }[] =
    [
        {
            x: 0,
            y: 0,
            node: node({
                stagedSummary: '1 variable',
                staged: 'restart',
                brokenReferences: 1,
                securityUpdates: 5,
            }),
        },
        {
            x: 0,
            y: 230,
            node: node({
                id: 'svc_api',
                instanceId: 'ins_api',
                name: 'api',
                logo: 'laravel',
                subtitle: 'acme/api',
                domain: 'api-production.acme.sslip.io',
                server: null,
                status: {
                    state: 'progress',
                    reason: 'deploying',
                    label: 'Deploying',
                    since: minutesAgo(1),
                    deploymentId: 'dpl_1',
                    detail: null,
                    cause: null,
                    remedy: null,
                    storageId: null,
                },
                firstDeploy: {
                    deploymentId: 'dpl_1',
                    startedAt: minutesAgo(1),
                    lastLine: '#9 [build 4/6] RUN composer install --no-dev',
                    steps: [
                        {
                            label: 'Build',
                            status: 'running',
                            startedAt: minutesAgo(1),
                            finishedAt: null,
                        },
                        {
                            label: 'Start',
                            status: 'pending',
                            startedAt: null,
                            finishedAt: null,
                        },
                        {
                            label: 'Health check',
                            status: 'pending',
                            startedAt: null,
                            finishedAt: null,
                        },
                        {
                            label: 'Route',
                            status: 'pending',
                            startedAt: null,
                            finishedAt: null,
                        },
                    ],
                },
            }),
        },
        {
            x: 520,
            y: 0,
            node: node({
                ...database,
                id: 'svc_postgres',
                instanceId: 'ins_postgres',
                name: 'postgres',
                logo: 'postgres',
                subtitle: 'PostgreSQL 18',
                status: {
                    state: 'active',
                    reason: 'running',
                    label: 'Running',
                    since: minutesAgo(600),
                    deploymentId: null,
                    detail: null,
                    cause: null,
                    remedy: null,
                    storageId: null,
                },
                backup: backup('ok', minutesAgo(180)),
                restoreTestedAt: minutesAgo(60 * 24 * 5),
            }),
        },
        {
            x: 520,
            y: 200,
            node: node({
                ...database,
                id: 'svc_redis',
                instanceId: 'ins_redis',
                name: 'redis',
                logo: 'valkey',
                subtitle: 'Valkey 8',
                status: {
                    state: 'active',
                    reason: 'running',
                    label: 'Running',
                    since: minutesAgo(600),
                    deploymentId: null,
                    detail: null,
                    cause: null,
                    remedy: null,
                    storageId: null,
                },
                backup: backup('unconfigured'),
            }),
        },
        {
            x: 0,
            y: 620,
            node: node({
                id: 'svc_report',
                instanceId: 'ins_report',
                name: 'Nightly report',
                kind: 'cron',
                logo: 'cron',
                subtitle: 'Cron of api',
                domain: null,
                privateAddress: null,
                schedule: '30 3 * * 1-5',
                status: {
                    state: 'idle',
                    reason: 'stopped',
                    label: 'Waiting',
                    since: null,
                    deploymentId: null,
                    detail: null,
                    cause: null,
                    remedy: null,
                    storageId: null,
                },
            }),
        },
    ];

const actions: NodeActions = {
    openService: () => undefined,
    openMenu: () => undefined,
    canConsole: true,
    backupsHref: () => '#',
};

const nodeTypes = { service: ServiceNode, 'group-frame': GroupFrame };
const edgeTypes = { connection: ConnectionEdge };

function SampleCanvas() {
    const nodes = useMemo((): Node[] => {
        const services = SAMPLE.map(({ node: data, x, y }) => ({
            id: data.id,
            type: 'service',
            position: { x, y },
            data: { ...data, connectable: false },
            draggable: false,
        }));
        const frames = framesFor(
            SAMPLE.map(({ node: data, x, y }) => ({
                id: data.id,
                group: groupOf(data),
                x,
                y,
                width: 264,
                height: data.firstDeploy ? 165 : 170,
            })),
        ).map((frame) => ({
            id: `group-${frame.id}`,
            type: 'group-frame',
            position: { x: frame.x, y: frame.y },
            width: frame.width,
            height: frame.height,
            data: { group: frame.id, count: frame.count, framed: frame.framed },
            draggable: false,
            selectable: false,
            zIndex: -1,
        }));

        return [...frames, ...services];
    }, []);
    const edges: Edge[] = [
        {
            id: 'con_1',
            source: 'svc_web',
            target: 'svc_postgres',
            type: 'connection',
            data: {
                id: 'con_1',
                type: 'connection',
                source: 'svc_web',
                target: 'svc_postgres',
                variables: ['DATABASE_URL'],
                staged: false,
            },
        },
        {
            id: 'con_2',
            source: 'svc_api',
            target: 'svc_redis',
            type: 'connection',
            data: {
                id: 'con_2',
                type: 'connection',
                source: 'svc_api',
                target: 'svc_redis',
                variables: ['REDIS_URL', 'REDIS_HOST', 'REDIS_PASSWORD'],
                staged: false,
            },
        },
    ];

    return (
        <div className="relative h-[640px] overflow-hidden rounded-xl border">
            <NodeActionsContext.Provider value={actions}>
                <ReactFlow
                    className="launchroom-canvas"
                    nodes={nodes}
                    edges={edges}
                    nodeTypes={nodeTypes}
                    edgeTypes={edgeTypes}
                    fitView
                    fitViewOptions={{ padding: 0.15 }}
                    nodesDraggable={false}
                    nodesConnectable={false}
                    proOptions={{ hideAttribution: true }}
                />
            </NodeActionsContext.Provider>
        </div>
    );
}

type XY = { x: number; y: number };

/**
 * Right click on the canvas and on a node, as the project canvas wires
 * them: the canvas menu lists the Add sheet's choices, the node menu is
 * the one ⋯ opens. Picking an item only closes the menu here.
 */
function ContextMenuCanvas() {
    const [pane, setPane] = useState<XY | null>(null);
    const [nodeMenu, setNodeMenu] = useState<XY | null>(null);
    const web = SAMPLE[0].node;
    const nodes = useMemo(
        (): Node[] => [
            {
                id: web.id,
                type: 'service',
                position: { x: 0, y: 0 },
                data: { ...web, connectable: false },
                draggable: false,
            },
        ],
        [web],
    );
    const at = (event: { clientX: number; clientY: number }): XY => ({
        x: event.clientX,
        y: event.clientY,
    });

    return (
        <div
            className="relative h-[420px] overflow-hidden rounded-xl border"
            data-gallery="canvas-context-menu"
        >
            <NodeActionsContext.Provider
                value={{ ...actions, openMenu: (_id, xy) => setNodeMenu(xy) }}
            >
                <ReactFlow
                    className="launchroom-canvas"
                    nodes={nodes}
                    edges={[]}
                    nodeTypes={nodeTypes}
                    fitView
                    fitViewOptions={{ padding: 1.2, maxZoom: 1 }}
                    nodesDraggable={false}
                    nodesConnectable={false}
                    onPaneContextMenu={(event) => {
                        event.preventDefault();
                        setNodeMenu(null);
                        setPane(at(event));
                    }}
                    onNodeContextMenu={(event) => {
                        event.preventDefault();
                        setPane(null);
                        setNodeMenu(at(event));
                    }}
                    proOptions={{ hideAttribution: true }}
                />
            </NodeActionsContext.Provider>
            <p className="pointer-events-none absolute top-3 left-4 type-small text-muted-foreground">
                Right click the canvas or the service
            </p>
            {pane && (
                <CanvasContextMenu
                    position={pane}
                    onAdd={() => setPane(null)}
                    onFit={() => setPane(null)}
                    onTidy={() => setPane(null)}
                    onClose={() => setPane(null)}
                />
            )}
            {nodeMenu && (
                <NodeContextMenu
                    node={{
                        ...web,
                        status: { ...web.status, deploymentId: 'dpl_web' },
                    }}
                    position={nodeMenu}
                    canDeploy
                    canManage
                    onAction={() => setNodeMenu(null)}
                    onClose={() => setNodeMenu(null)}
                />
            )}
        </div>
    );
}

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-small text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

/**
 * Canvas states of U22, U30 and U48 (D120): groups framed only from two
 * services (Public, Internal, Data), a broken reference and "5 security
 * updates" on web, a first deploy with its steps and newest log line, a
 * database with its last backup and test restore, one without backup
 * storage, labels that stay inside the gap, the phone list and the Add
 * sheet.
 */
export default function W5CanvasStates() {
    return (
        <ReactFlowProvider>
            <div className="flex flex-col gap-8">
                <State label="Canvas: two Public services framed, Data framed, a lone cron with its heading only">
                    <SampleCanvas />
                </State>
                <State label="Right click: the canvas menu (Add a service, Fit, Tidy) and the node menu">
                    <ContextMenuCanvas />
                </State>
                <State label="Phone list">
                    <div className="max-w-[390px] rounded-xl border bg-background">
                        <CanvasList
                            nodes={SAMPLE.map(({ node: data }) => data)}
                            onOpen={() => undefined}
                            onAdd={() => undefined}
                        />
                    </div>
                </State>
                <State label="Add a service">
                    <Button
                        variant="outline"
                        className="self-start"
                        onClick={() => openAddService()}
                    >
                        Open the Add sheet
                    </Button>
                    <AddServiceSheet
                        project="prj_gallery"
                        environment="env_gallery"
                        engines={[]}
                        parents={[]}
                    />
                </State>
            </div>
        </ReactFlowProvider>
    );
}
