import { Link } from '@inertiajs/react';
import { Globe, LayoutDashboard, MapPin, Package } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { DeviceImage } from '@/components/devices/device-image';
import { Status, serverStatus } from '@/components/status';
import { nodeFrame, Topology } from '@/components/topology/topology';
import type {
    LineStyle,
    TopologyLine,
    TopologyNode,
} from '@/components/topology/topology';
import { deviceKind, deviceStatus } from '@/features/servers/format';
import { formatLinkSpeed, linkLabel } from '@/features/servers/link-format';
import { formatLatency } from '@/lib/format';
import { roleIcons } from '@/features/servers/server-status';
import { cn } from '@/lib/utils';
import { show } from '@/routes/servers';

type Server = App.Data.Servers.ServerData;
type MeshLink = App.Data.Servers.MeshLinkData;

/** What a node does, as icons: its roles, plus the dashboard and image registry on the control plane. */
type Duty = {
    key: 'dashboard' | 'registry' | 'edge' | 'runtime' | 'build';
    icon: LucideIcon;
    label: string;
};

type LineKind = 'public' | MeshLink['path'];

const styles: Record<LineKind, LineStyle> = {
    public: { stroke: 'var(--foreground)', label: 'Public traffic' },
    direct: { stroke: 'var(--signal)', label: 'Private network, direct' },
    relay: {
        stroke: 'var(--signal)',
        dash: '4 4',
        label: 'Relayed, still encrypted',
    },
    idle: {
        stroke: 'var(--signal)',
        dash: '1 4',
        opacity: 0.5,
        label: 'Idle, connects on first use',
    },
};

const NODE_H = 120;
const INTERNET_W = 116;

const DASHBOARD: Duty = {
    key: 'dashboard',
    icon: LayoutDashboard,
    label: 'Runs the dashboard',
};
const REGISTRY: Duty = {
    key: 'registry',
    icon: Package,
    label: 'Stores images',
};

/** What a role does, as the node says it. */
const dutyWords: Record<'edge' | 'runtime' | 'build', string> = {
    edge: 'Serves traffic',
    runtime: 'Runs apps',
    build: 'Builds',
};

function duties(server: Server): Duty[] {
    const out: Duty[] = (['edge', 'runtime', 'build'] as const)
        .filter((role) => server.roles.includes(role))
        .map((role) => ({
            key: role,
            icon: roleIcons[role],
            label: dutyWords[role],
        }));

    // The image registry runs next to the dashboard (deploy/control-plane), or on a server with the registry role.
    if (server.isControlPlane || server.roles.includes('registry')) {
        out.push(REGISTRY);
    }

    if (server.isControlPlane) {
        out.unshift(DASHBOARD);
    }

    return out;
}

/** One word per duty on a node (the icon carries the rest). */
const dutyShort: Record<Duty['key'], string> = {
    dashboard: 'Dashboard',
    registry: 'Images',
    edge: 'Traffic',
    runtime: 'Apps',
    build: 'Builds',
};

const pathWords: Record<'direct' | 'relay' | 'idle', string> = {
    direct: 'Direct',
    relay: 'Relayed',
    idle: 'Idle',
};

/**
 * Who does what in the system (Servers page overview): public traffic from
 * the internet to the edges, the servers that run apps and build images,
 * the dashboard and image registry, and the private-network links between
 * servers as their launchroomd reported them (solid direct, dashed
 * relayed, dotted idle), labelled with what launchroomd measured: the round
 * trip and the slower direction's transfer rate ("12 ms, 480 Mbit/s",
 * both directions on hover). Status per node is the device LED and one
 * word. Tiers run left to right (internet → edges → the rest) and stack on
 * narrow screens, where the labels move to the line's tooltip.
 */
export function FleetTopology({
    servers,
    links,
    usage,
    children,
}: {
    servers: Server[];
    links: MeshLink[];
    /** Latest CPU and memory per server id (the Servers page's fleet metrics). */
    usage?: Map<string, App.Data.Metrics.ServerUsageData>;
    /** System-wide facts under the diagram. */
    children?: ReactNode;
}) {
    const active = servers.filter((server) => server.status !== 'revoked');
    const order = (a: Server, b: Server) =>
        Number(b.isControlPlane) - Number(a.isControlPlane) ||
        a.name.localeCompare(b.name);
    const edges = active.filter((s) => s.roles.includes('edge')).sort(order);
    const rest = active.filter((s) => !s.roles.includes('edge')).sort(order);
    const hasControlPlane = active.some((server) => server.isControlPlane);
    const toNode = (server: Server): TopologyNode => ({
        id: server.id,
        name: server.name,
        height: NODE_H,
        content: (
            <ServerNode
                server={server}
                duties={duties(server)}
                usage={usage?.get(server.id)}
            />
        ),
    });
    const internet: TopologyNode = {
        id: 'internet',
        name: 'Internet',
        width: INTERNET_W,
        height: NODE_H,
        content: <InternetNode />,
    };
    const dashboard: TopologyNode = {
        id: 'dashboard',
        name: 'Dashboard',
        height: NODE_H,
        content: <DashboardNode duties={[DASHBOARD, REGISTRY]} />,
    };
    const tiers = [
        edges.length > 0 ? [internet] : [],
        edges.map(toNode),
        [
            ...rest.map(toNode),
            ...(!hasControlPlane && active.length > 0 ? [dashboard] : []),
        ],
    ].filter((tier) => tier.length > 0);

    const nameOf = (id: string) =>
        active.find((server) => server.id === id)?.name ?? 'another server';

    const lines: TopologyLine<LineKind>[] = [
        ...edges.map((server) => ({
            key: `internet-${server.id}`,
            from: 'internet',
            to: server.id,
            kind: 'public' as const,
            label: `Public traffic reaches ${server.name}`,
        })),
        ...links.map((link) => ({
            key: `${link.from}-${link.to}`,
            from: link.from,
            to: link.to,
            kind: link.path,
            label: [
                `${pathWords[link.path]}${link.relay ? ` via ${link.relay}` : ''}`,
                link.latencyMs !== null
                    ? `${formatLatency(link.latencyMs)} round trip`
                    : null,
                ...link.speeds.map(
                    (speed) =>
                        `${nameOf(speed.from)} to ${nameOf(speed.to)} ${formatLinkSpeed(speed.mbps)}`,
                ),
            ]
                .filter(Boolean)
                .join(', '),
            // The whole label where it fits, else the round trip alone.
            texts: [
                linkLabel(link),
                link.latencyMs !== null ? formatLatency(link.latencyMs) : null,
            ].filter((text) => text !== null),
        })),
        // Another team's dashboard server: what we know is each server's path to it.
        ...(!hasControlPlane
            ? active.flatMap((server) =>
                  server.mesh?.pathToControlPlane
                      ? [
                            {
                                key: `${server.id}-dashboard`,
                                from: server.id,
                                to: 'dashboard',
                                kind: server.mesh.pathToControlPlane,
                                label: pathWords[
                                    server.mesh.pathToControlPlane
                                ],
                            },
                        ]
                      : [],
              )
            : []),
    ];

    const names = new Map(tiers.flat().map((node) => [node.id, node.name]));
    const measured = lines.filter((line) => line.texts?.length);

    return (
        <Topology
            title="Server topology"
            columns={tiers}
            lines={lines}
            styles={styles}
            details={
                measured.length > 0 && (
                    <ul
                        aria-label="Measured links"
                        className="grid gap-x-6 gap-y-1.5 border-t pt-4 sm:grid-cols-2"
                    >
                        {measured.map((line) => (
                            <li
                                key={line.key}
                                title={line.label}
                                className="flex min-w-0 items-baseline justify-between gap-3 type-small"
                            >
                                <span className="truncate text-muted-foreground">
                                    {names.get(line.from)} –{' '}
                                    {names.get(line.to)}
                                </span>
                                <span className="shrink-0 type-mono-small tabular-nums">
                                    {line.texts?.[0]}
                                </span>
                            </li>
                        ))}
                    </ul>
                )
            }
        >
            {children}
        </Topology>
    );
}

/**
 * What a server does, as role icons with one word each ("Apps", "Traffic"),
 * so a node never truncates its duties; the full words are the label.
 */
function DutyWords({ duties }: { duties: Duty[] }) {
    return (
        <span
            className="flex flex-wrap items-center gap-x-2.5 gap-y-1 type-small text-muted-foreground"
            title={duties.map((duty) => duty.label).join(', ')}
        >
            {duties.map((duty) => {
                const Icon = duty.icon;

                return (
                    <span
                        key={duty.key}
                        className="inline-flex items-center gap-1"
                    >
                        <Icon aria-hidden="true" className="size-3 shrink-0" />
                        {dutyShort[duty.key]}
                    </span>
                );
            })}
        </span>
    );
}

function NodeUsage({
    usage,
}: {
    usage: App.Data.Metrics.ServerUsageData | undefined;
}) {
    const current = usage?.current ?? null;
    const cpu = current?.cpuPct ?? null;
    const mem =
        current?.memUsedMb != null && current.memTotalMb
            ? (current.memUsedMb / current.memTotalMb) * 100
            : null;

    if (cpu === null && mem === null) {
        return null;
    }

    return (
        <span className="type-small text-muted-foreground tabular-nums">
            {[
                cpu !== null ? `CPU ${Math.round(cpu)}%` : null,
                mem !== null ? `memory ${Math.round(mem)}%` : null,
            ]
                .filter(Boolean)
                .join(', ')}
        </span>
    );
}

const frame = cn(nodeFrame, 'flex items-center gap-3 px-3');

function InternetNode() {
    return (
        <div className={cn(frame, 'justify-center bg-recessed')}>
            <Globe
                aria-hidden="true"
                className="size-4 text-muted-foreground"
            />
            <span className="type-label">Internet</span>
        </div>
    );
}

function DashboardNode({ duties }: { duties: Duty[] }) {
    return (
        <div className={frame}>
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-recessed text-muted-foreground">
                <LayoutDashboard aria-hidden="true" className="size-4" />
            </span>
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="truncate type-label">Dashboard</span>
                <DutyWords duties={duties} />
            </span>
        </div>
    );
}

function ServerNode({
    server,
    duties,
    usage,
}: {
    server: Server;
    duties: Duty[];
    usage?: App.Data.Metrics.ServerUsageData;
}) {
    const { state, label } = serverStatus[server.status];
    const place = server.location?.label ?? null;

    return (
        <Link
            href={show(server.id)}
            className={cn(
                frame,
                'items-start py-3 outline-none hover:border-border-strong focus-visible:ring-2 focus-visible:ring-signal',
            )}
            title={`${server.name}: ${label}`}
            aria-label={`${server.name}, ${label}. ${duties.map((duty) => duty.label).join(', ')}`}
        >
            <DeviceImage
                device={deviceKind(server)}
                status={deviceStatus(server.status)}
                size={52}
                className="mt-1 shrink-0"
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="truncate type-label" title={server.name}>
                    {server.name}
                </span>
                {server.status !== 'online' ? (
                    <Status
                        state={state}
                        label={label}
                        className="type-small"
                    />
                ) : (
                    <NodeUsage usage={usage} />
                )}
                <DutyWords duties={duties} />
                {place && (
                    <span className="inline-flex min-w-0 items-center gap-1 type-small text-muted-foreground">
                        <MapPin
                            aria-hidden="true"
                            className="size-3 shrink-0"
                        />
                        <span className="truncate">{place}</span>
                    </span>
                )}
            </span>
        </Link>
    );
}
