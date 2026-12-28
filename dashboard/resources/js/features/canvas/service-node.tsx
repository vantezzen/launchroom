import { Link } from '@inertiajs/react';
import { Handle, Position } from '@xyflow/react';
import {
    ArrowUpRight,
    Ellipsis,
    HardDrive,
    Rocket,
    ScrollText,
    Settings,
    SquareTerminal,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { NodeProps } from '@xyflow/react';
import { createContext, memo, useContext } from 'react';
import type { MouseEvent, ReactNode } from 'react';
import { AlertsChip } from '@/components/attention-chip';
import { Sparkline } from '@/components/charts/sparkline';
import { nodeCue, Status } from '@/components/status';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { sharedElement } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { show as showStorage } from '@/routes/storage';
import { NODE_WIDTH } from './auto-layout';
import { useServiceMetrics } from './canvas-metrics';
import type { ServiceFlowNode } from './types';
import { formatCompact, formatMemory, formatShare } from '@/lib/format';
import { LiveCheck } from '@/components/live-check';
import { Logo } from '@/components/logo';
import { ServiceGlyph } from '@/components/service-glyph';
import { StagedChip } from '@/features/staged-changes/effects';
import { openStagedChanges } from '@/features/staged-changes/staged-changes-sheet';
import { describeCron, parseCron } from '@/features/service-settings/cron';
import {
    runsWithoutStorage,
    statusDetail,
} from '@/features/service-status/live-status';
import { index as backupSettings } from '@/routes/backups';
import { BackupFact } from './backup-fact';
import { FirstDeployStrip } from './first-deploy-strip';
import { useGoLive } from './use-go-live';
import { brokenReferencesLabel, nodeSignals } from './node-facts';

/** Settings → Backups, where storage is added (the setup card). */
const BACKUP_STORAGE_HREF = `${backupSettings().url}#setup`;

/**
 * What a node's toolbar can do, provided by the canvas (service-canvas.tsx):
 * open a panel tab, open the node's menu at a point. `canConsole` follows
 * the panel's own rule for its Console tab.
 */
export type NodeActions = {
    openService: (serviceId: string, tab?: string) => void;
    openMenu: (serviceId: string, position: { x: number; y: number }) => void;
    canConsole: boolean;
    /** A service's Backups settings, opened as the panel (the node's backup line). */
    backupsHref: (serviceId: string) => string;
};

export const NodeActionsContext = createContext<NodeActions | null>(null);

/**
 * The error rate past which a node's traffic line turns amber (the
 * default of the `error_rate_high` alert, docs/15 §3.4) and red (where that
 * alert turns critical). The number is always shown, so colour is never
 * the only cue.
 */
const ERROR_WARN_PCT = 5;
const ERROR_CRITICAL_PCT = 25;

/** "×2 on fra-1, hel-1", "Scaled to zero", "Served by the edge". */
function placementLine(node: App.Data.Canvas.CanvasNodeData): string | null {
    if (node.servedByEdge) {
        return 'Served by the edge';
    }

    if (node.replicas === 0) {
        return 'Scaled to zero';
    }

    if (node.server) {
        const place =
            node.disk === null ? node.server : `${node.disk} on ${node.server}`;

        return node.replicas > 1 ? `×${node.replicas} on ${place}` : place;
    }

    return node.replicas > 1 ? `×${node.replicas}` : node.disk;
}

/** "Weekdays at 03:30" for a cron's expression; the expression itself if it can't be put in words. */
function scheduleLine(cron: string | null): string | null {
    if (cron === null) {
        return null;
    }

    const parsed = parseCron(cron);

    return 'cron' in parsed ? describeCron(parsed.cron) : cron;
}

/**
 * A service on the canvas (design-system §6 "Canvas node", direction §9.4):
 * logo, name and one subtitle; the status line with its open alerts and
 * security updates as one attention chip; broken references (they block
 * Apply); a first deploy's steps and newest log line; one key fact (address,
 * or the backup line with its last test restore); a footer strip: for
 * services with public traffic the requests of the last hour (sparkline,
 * req/min) and the error rate, else the CPU sparkline and memory; then
 * placement. Hovering, focusing or selecting a node shows its toolbar
 * (panel tabs, the live URL, the menu). Selected: 2 px foreground ring. Staged:
 * dashed signal outline + chip, and what is staged in words ("1 variable
 * and 2 settings", opens the review). A staged removal: dimmed, name struck
 * through, "Removed when applied". Degraded: amber ring + chip. Failed:
 * only the status line turns red. Going live while on screen: the status
 * cross-fades and a check draws once (240 ms), then the dot returns (D166).
 */
export const ServiceNode = memo(function ServiceNode({
    data,
    selected,
}: NodeProps<ServiceFlowNode>) {
    const usage = useServiceMetrics(data.id);
    const goLive = useGoLive(data.status.state);
    const actions = useContext(NodeActionsContext);
    const staged = data.staged !== null;
    const brokenReferences = data.brokenReferences;
    const degraded = data.placementIssue !== null;
    const fact =
        data.domain ?? data.privateAddress?.replace(/^https?:\/\//, '');
    const backup =
        data.kind === 'database' || data.volume !== null ? data.backup : null;
    const placement = placementLine(data);
    const schedule = data.kind === 'cron' ? scheduleLine(data.schedule) : null;
    const cpu = usage?.cpuCores ?? [];
    // A Bucket service whose files live at a provider runs nothing here
    // (D150), and neither does an external service (D159).
    const atProvider =
        (data.storage?.provider ?? null) !== null ||
        (data.external ?? null) !== null;
    const hasCpu =
        !data.servedByEdge &&
        !atProvider &&
        cpu.some((value) => value !== null && value > 0);
    // A static site runs no container (D149): it uses no memory.
    const memory =
        data.servedByEdge || atProvider ? 0 : (usage?.currentMemMb ?? null);
    // Public services: traffic of the last hour instead of CPU and memory.
    const traffic =
        usage?.requests && usage.requests.totals.requests > 0
            ? usage.requests
            : null;
    const errorRate = traffic?.totals.errorRatePct ?? null;
    const showFooter =
        traffic !== null ||
        hasCpu ||
        memory !== null ||
        placement !== null ||
        data.volume !== null ||
        schedule !== null;

    return (
        <div
            className={cn(
                'service-node group/node relative flex flex-col rounded-[14px] border bg-card text-left shadow-card',
                'transition-[box-shadow,outline-color,opacity] duration-fast ease-enter motion-reduce:transition-none',
                selected && 'ring-2 ring-foreground',
                !selected && degraded && 'ring-2 ring-status-progress/60',
                staged &&
                    'outline-[1.5px] outline-offset-[3px] outline-signal outline-dashed',
                data.removed && 'opacity-60',
            )}
            style={{ width: NODE_WIDTH }}
        >
            <Handle
                type="target"
                position={Position.Left}
                isConnectable={data.connectable}
            />

            {actions && !data.removed && (
                <NodeToolbar node={data} actions={actions} visible={selected} />
            )}

            <div className="flex flex-col gap-3 p-4">
                <div className="flex items-start gap-3">
                    <ServiceGlyph
                        logo={data.logo}
                        style={
                            selected ? undefined : sharedElement('svc', data.id)
                        }
                    />
                    <div className="flex min-w-0 flex-1 flex-col">
                        <span
                            className={cn(
                                'truncate type-label text-[14px] leading-5 font-semibold',
                                data.removed &&
                                    'line-through decoration-muted-foreground',
                            )}
                        >
                            {data.name}
                        </span>
                        {data.storage ? (
                            <span className="flex min-w-0 items-center gap-1.5 type-small text-muted-foreground">
                                {data.storage.logo ? (
                                    <Logo
                                        kind={data.storage.logo}
                                        size={20}
                                        decorative
                                        className="size-4 rounded-[4px]"
                                    />
                                ) : (
                                    <HardDrive
                                        aria-hidden="true"
                                        className="size-3.5 shrink-0"
                                    />
                                )}
                                <span className="truncate">
                                    {data.storage.label}
                                </span>
                            </span>
                        ) : (
                            <span className="truncate type-small text-muted-foreground">
                                {data.subtitle}
                            </span>
                        )}
                    </div>
                    {staged && data.staged && (
                        <StagedChip effect={data.staged} />
                    )}
                    {!staged && !degraded && data.servedByEdge && (
                        <span
                            title="Served by the edge from the build's files"
                            className="inline-flex h-5 shrink-0 items-center rounded-full border px-2 type-small text-muted-foreground"
                        >
                            Static
                        </span>
                    )}
                    {!staged && degraded && (
                        <span className="inline-flex h-5 shrink-0 items-center gap-1 rounded-full bg-status-progress-soft px-2 type-small text-status-progress">
                            <TriangleAlert
                                aria-hidden="true"
                                className="size-3"
                            />
                            {data.placementIssue?.kind ===
                            'stateful_server_down'
                                ? 'Server down'
                                : 'Degraded'}
                        </span>
                    )}
                </div>

                <div className="flex min-w-0 flex-col gap-1">
                    <div className="flex min-w-0 items-center gap-2">
                        {/* Status changes cross-fade; going live draws
                            the check once (D166). */}
                        <span
                            key={`${data.status.state}:${goLive}`}
                            className="flex min-w-0 motion-safe:animate-in motion-safe:duration-base motion-safe:ease-enter motion-safe:fade-in-0"
                        >
                            {goLive ? (
                                <span className="inline-flex min-w-0 items-center gap-1.5 type-small">
                                    <LiveCheck className="size-3.5" />
                                    <span className="truncate">
                                        {data.status.label}
                                    </span>
                                </span>
                            ) : (
                                <Status
                                    state={data.status.state}
                                    cue={nodeCue(data.status)}
                                    label={data.status.label}
                                    detail={
                                        runsWithoutStorage(data.status) ? (
                                            <Link
                                                href={showStorage(
                                                    data.status.storageId ?? '',
                                                )}
                                                title="Open the storage"
                                                className="nodrag nopan rounded-sm text-status-progress hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                onClick={(event) =>
                                                    event.stopPropagation()
                                                }
                                            >
                                                {data.status.cause}
                                            </Link>
                                        ) : (
                                            (statusDetail(data.status) ??
                                            undefined)
                                        )
                                    }
                                    className="min-w-0 type-small"
                                />
                            )}
                        </span>
                        <AlertsChip
                            alerts={nodeSignals(data)}
                            size="sm"
                            className="nodrag nopan ml-auto"
                            stopPropagation
                        />
                    </div>
                    {data.removed ? (
                        <span className="type-small text-status-error">
                            Removed when applied
                        </span>
                    ) : (
                        data.stagedSummary && (
                            <button
                                type="button"
                                title="Review the staged changes"
                                className="nodrag nopan inline-flex min-w-0 items-center gap-1.5 self-start rounded-sm type-small text-signal hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                onClick={(event) => {
                                    event.stopPropagation();
                                    openStagedChanges();
                                }}
                            >
                                <span
                                    aria-hidden="true"
                                    className="size-1.5 shrink-0 rounded-full border border-dashed border-signal"
                                />
                                <span className="truncate">
                                    {data.stagedSummary}
                                </span>
                                <span className="sr-only"> staged</span>
                            </button>
                        )
                    )}
                    {brokenReferences > 0 && !data.removed && (
                        <button
                            type="button"
                            title="Open the variables to fix the references"
                            className="nodrag nopan inline-flex min-w-0 items-center gap-1.5 self-start rounded-sm type-small text-status-progress hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            onClick={(event) => {
                                event.stopPropagation();
                                actions?.openService(data.id, 'variables');
                            }}
                        >
                            <TriangleAlert
                                aria-hidden="true"
                                className="size-3 shrink-0"
                            />
                            <span className="truncate">
                                {brokenReferencesLabel(brokenReferences)}
                            </span>
                        </button>
                    )}
                    {data.firstDeploy && (
                        <FirstDeployStrip
                            deploy={data.firstDeploy}
                            className="mt-1"
                        />
                    )}
                    {/* A database has one fact line, its backups. An app's address
                        is what you look for, also when it has a volume. */}
                    {fact && !(backup && data.kind === 'database') && (
                        <span className="truncate type-mono-small text-muted-foreground">
                            {fact}
                        </span>
                    )}
                    {backup && (
                        <BackupFact
                            health={backup}
                            restoreTestedAt={data.restoreTestedAt}
                            backupsHref={actions?.backupsHref(data.id)}
                            storageHref={BACKUP_STORAGE_HREF}
                        />
                    )}
                </div>
            </div>

            {showFooter && (
                <div className="flex h-9 items-center gap-2 border-t px-4 type-small text-muted-foreground tabular-nums">
                    {traffic && (
                        <>
                            <Sparkline
                                values={traffic.requestsPerSecond}
                                label={`${data.name} requests, last hour`}
                                height={16}
                                min={0}
                                className="w-16 shrink-0"
                            />
                            <span className="shrink-0">
                                {formatCompact(
                                    traffic.totals.requestsPerSecond * 60,
                                )}{' '}
                                req/min
                            </span>
                            {errorRate !== null && (
                                <span
                                    className={cn(
                                        'inline-flex shrink-0 items-center gap-1',
                                        errorRate >= ERROR_CRITICAL_PCT
                                            ? 'text-status-error'
                                            : errorRate >= ERROR_WARN_PCT &&
                                                  'text-status-progress',
                                    )}
                                >
                                    {errorRate >= ERROR_WARN_PCT && (
                                        <TriangleAlert
                                            aria-hidden="true"
                                            className="size-3"
                                        />
                                    )}
                                    {formatShare(errorRate)} errors
                                </span>
                            )}
                        </>
                    )}
                    {!traffic && hasCpu && (
                        <Sparkline
                            values={cpu}
                            label={`${data.name} CPU, last hour`}
                            height={16}
                            min={0}
                            className="w-16 shrink-0"
                        />
                    )}
                    {!traffic && memory !== null && (
                        <span className="shrink-0">{formatMemory(memory)}</span>
                    )}
                    {!traffic &&
                        data.volume &&
                        memory === null &&
                        !atProvider && (
                            <span className="flex min-w-0 items-center gap-1">
                                <HardDrive
                                    aria-hidden="true"
                                    className="size-3 shrink-0"
                                />
                                <span className="truncate font-mono">
                                    {data.volume}
                                </span>
                            </span>
                        )}
                    {schedule && (
                        <span className="min-w-0 truncate">{schedule}</span>
                    )}
                    {data.kind === 'cron' && data.request && (
                        <span className="min-w-0 truncate font-mono">
                            {data.request}
                        </span>
                    )}
                    {placement && (
                        <span className="ml-auto min-w-0 truncate">
                            {placement}
                        </span>
                    )}
                </div>
            )}

            <Handle
                type="source"
                position={Position.Right}
                isConnectable={data.connectable}
            />
        </div>
    );
});

/** The panel tabs the toolbar opens, in the panel's order. */
const TOOLBAR_TABS: { tab: string; label: string; icon: LucideIcon }[] = [
    { tab: 'deployments', label: 'Deployments', icon: Rocket },
    { tab: 'logs', label: 'Logs', icon: ScrollText },
    { tab: 'console', label: 'Console', icon: SquareTerminal },
    { tab: 'settings', label: 'Settings', icon: Settings },
];

/**
 * The node's floating toolbar (design-system §13.8 "Canvas node"): icon
 * buttons for the Deployments, Logs, Console and Settings tabs of the
 * panel, the live URL and the node's menu, one click from the canvas. Each
 * names itself in a tooltip. It sits inside the node so moving the pointer
 * onto it keeps it open, fades in on hover, keyboard focus or selection,
 * and never starts a drag or opens the panel by itself.
 */
function NodeToolbar({
    node,
    actions,
    visible,
}: {
    node: App.Data.Canvas.CanvasNodeData;
    actions: NodeActions;
    visible: boolean;
}) {
    const stop = (event: MouseEvent) => event.stopPropagation();
    const button =
        'inline-flex size-7 items-center justify-center rounded-md text-muted-foreground hover:bg-(--hover) hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--signal)';
    // An external service runs elsewhere (D159): only its settings.
    const tabs = TOOLBAR_TABS.filter(({ tab }) =>
        node.kind === 'external'
            ? tab === 'settings'
            : tab !== 'console' || actions.canConsole,
    );

    return (
        <div
            role="toolbar"
            aria-label={`${node.name} actions`}
            className={cn(
                'service-node-toolbar nodrag nopan absolute -top-10 right-0 z-10 pb-2',
                'opacity-0 transition-opacity duration-fast ease-enter motion-reduce:transition-none',
                'group-hover/node:opacity-100 focus-within:opacity-100',
                visible && 'opacity-100',
            )}
            onClick={stop}
            onPointerDown={stop}
            onDoubleClick={stop}
        >
            <div className="flex items-center gap-0.5 rounded-lg border bg-card p-0.5 shadow-float">
                {tabs.map(({ tab, label, icon: Icon }) => (
                    <ToolbarButton
                        key={tab}
                        className={button}
                        label={label}
                        onClick={() => actions.openService(node.id, tab)}
                    >
                        <Icon aria-hidden="true" className="size-3.5" />
                    </ToolbarButton>
                ))}
                {node.domain && (
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <a
                                href={`https://${node.domain}`}
                                target="_blank"
                                rel="noreferrer"
                                className={button}
                                aria-label={`Open ${node.domain} in a new tab`}
                            >
                                <ArrowUpRight
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            </a>
                        </TooltipTrigger>
                        <TooltipContent>Open {node.domain}</TooltipContent>
                    </Tooltip>
                )}
                <ToolbarButton
                    className={button}
                    label="More actions"
                    ariaLabel={`More actions for ${node.name}`}
                    onClick={(event) => {
                        const rect =
                            event.currentTarget.getBoundingClientRect();
                        actions.openMenu(node.id, {
                            x: rect.left,
                            y: rect.bottom + 4,
                        });
                    }}
                >
                    <Ellipsis aria-hidden="true" className="size-4" />
                </ToolbarButton>
            </div>
        </div>
    );
}

function ToolbarButton({
    label,
    ariaLabel = label,
    className,
    onClick,
    children,
}: {
    label: string;
    ariaLabel?: string;
    className: string;
    onClick: (event: MouseEvent<HTMLButtonElement>) => void;
    children: ReactNode;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <button
                    type="button"
                    aria-label={ariaLabel}
                    className={className}
                    onClick={(event) => {
                        event.stopPropagation();
                        onClick(event);
                    }}
                >
                    {children}
                </button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
