import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    ChevronRight,
    Clock,
    Network,
    ShieldCheck,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useDocsUrl } from '@/components/patterns/learn-more';
import { Section } from '@/components/patterns/section';
import { TimeAgo } from '@/components/time-ago';
import { Skeleton } from '@/components/ui/skeleton';
import { formatLatency, listNames, plural, shortAge } from '@/lib/format';
import { cn } from '@/lib/utils';
import { roleIcons, roleTitles } from '@/features/servers/server-status';
import { tab } from '@/routes/servers';

type Server = App.Data.Servers.ServerDetailData;

function Fact({
    icon,
    label,
    href,
    external = false,
    children,
    detail,
}: {
    icon: ReactNode;
    label: string;
    href: string;
    /** A docs page: opens in a new tab. */
    external?: boolean;
    children: ReactNode;
    detail?: ReactNode;
}) {
    const className =
        'group -m-3 flex items-start gap-3.5 rounded-lg p-3 transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none';
    const body = (
        <>
            <span
                aria-hidden="true"
                className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-lg bg-recessed text-muted-foreground"
            >
                {icon}
            </span>
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="type-small text-muted-foreground">
                    {label}
                </span>
                <span className="type-body">{children}</span>
                {detail && (
                    <span className="type-small text-muted-foreground">
                        {detail}
                    </span>
                )}
            </span>
            {external ? (
                <>
                    <ArrowUpRight
                        aria-hidden="true"
                        className="mt-1 size-4 shrink-0 text-faint opacity-0 transition-opacity duration-fast group-hover:opacity-100"
                    />
                    <span className="sr-only"> (opens in a new tab)</span>
                </>
            ) : (
                <ChevronRight
                    aria-hidden="true"
                    className="mt-1 size-4 shrink-0 text-faint opacity-0 transition-opacity duration-fast group-hover:opacity-100"
                />
            )}
        </>
    );

    return (
        <li className="min-w-0">
            {external ? (
                <a
                    href={href}
                    target="_blank"
                    rel="noreferrer"
                    className={className}
                >
                    {body}
                </a>
            ) : (
                <Link href={href} className={className}>
                    {body}
                </Link>
            )}
        </li>
    );
}

const order: App.Enums.ServerRole[] = ['runtime', 'edge', 'build', 'registry'];

/** "Runs apps, serves traffic and builds". */
function duties(roles: App.Enums.ServerRole[]): string {
    const words = order
        .filter((role) => roles.includes(role))
        .map((role) => roleTitles[role].toLowerCase());

    if (words.length === 0) {
        return 'Nothing yet';
    }

    const text = listNames(words);

    return text.charAt(0).toUpperCase() + text.slice(1);
}

function median(values: number[]): number | null {
    const sorted = [...values].sort((a, b) => a - b);

    return sorted.length > 0
        ? sorted[Math.floor((sorted.length - 1) / 2)]
        : null;
}

/**
 * Overview → Server summary (docs/08 §14): quiet facts that each open the
 * tab with the details: what it does, public traffic, the private network
 * (naming the servers it can't reach yet), the last report and, except on
 * a Mac, the basic hardening (D164, opens its docs page). What needs
 * the owner sits at the top of the page (ServerAttention). An offline
 * server's facts are as of its last report and say so.
 */
export function ServerGlance({
    server,
    edge,
    mesh,
    peers,
    unconnected,
    hardening = null,
    asOf = null,
}: {
    server: Server;
    edge: App.Data.Ingress.EdgeIngressStatusData | null;
    mesh: App.Data.Servers.ServerMeshData;
    /** Deferred: undefined while it loads. */
    peers: App.Data.Servers.MeshPeerData[] | undefined;
    /** Deferred with `peers`: the team's servers it has no link to yet. */
    unconnected: string[] | undefined;
    /** Automatic security updates and fail2ban; null on a Mac. */
    hardening?: App.Data.Servers.ServerHardeningData | null;
    /** Offline: when these facts were last true. */
    asOf?: string | null;
}) {
    const settings = tab({ server: server.id, tab: 'settings' }).url;
    const network = tab({ server: server.id, tab: 'network' }).url;
    const Duty = roleIcons.runtime;
    const Edge = roleIcons.edge;
    const latency = median(
        (peers ?? [])
            .map((peer) => peer.quality?.latencyMs ?? null)
            .filter((ms): ms is number => ms !== null),
    );
    const missing = unconnected ?? [];
    const docs = useDocsUrl();

    let privateNetwork: ReactNode;
    let privateDetail: ReactNode = null;

    if (peers === undefined) {
        privateNetwork = <Skeleton className="my-1 h-4 w-32" />;
    } else if (mesh.state === 'off' && peers.length === 0) {
        privateNetwork = 'Off';
        privateDetail =
            missing.length > 0 ? null : 'Turns on with a second server';
    } else if (peers.length === 0) {
        privateNetwork =
            missing.length > 0 ? 'Not connected yet' : 'No other servers';
        privateDetail = missing.length > 0 ? `to ${listNames(missing)}` : null;
    } else {
        privateNetwork = `Reaches ${peers.length === 1 ? 'one server' : `${peers.length} servers`}`;
        privateDetail =
            missing.length > 0
                ? `not ${listNames(missing)} yet`
                : latency !== null
                  ? `about ${formatLatency(latency)} round trip`
                  : null;
    }

    return (
        <Section
            title="Server summary"
            description={asOf ? `As of ${shortAge(asOf)}` : undefined}
        >
            <ul
                className={cn(
                    'grid gap-x-8 gap-y-6 rounded-xl border bg-card p-6 shadow-card sm:grid-cols-2',
                    hardening
                        ? 'lg:grid-cols-3 2xl:grid-cols-5'
                        : 'xl:grid-cols-4',
                    asOf && 'opacity-60',
                )}
            >
                <Fact
                    icon={<Duty className="size-3.5" />}
                    label="Roles"
                    href={`${settings}#roles`}
                    detail={
                        server.isControlPlane ? 'and runs this dashboard' : null
                    }
                >
                    {duties(server.roles)}
                </Fact>
                <Fact
                    icon={<Edge className="size-3.5" />}
                    label="Public traffic"
                    href={network}
                    detail={
                        edge
                            ? edge.state !== null && edge.state !== 'applied'
                                ? edge.problemTitle
                                : edge.routes !== null
                                  ? `${plural(edge.routes, 'address', 'addresses')} served`
                                  : null
                            : null
                    }
                >
                    {edge ? (
                        <>
                            Enters at{' '}
                            <span className="type-mono">
                                {edge.publicIpv4 ??
                                    edge.publicIpv6 ??
                                    'an unknown address'}
                            </span>
                        </>
                    ) : (
                        'Doesn’t serve traffic'
                    )}
                </Fact>
                <Fact
                    icon={<Network className="size-3.5" />}
                    label="Private network"
                    href={network}
                    detail={privateDetail}
                >
                    {privateNetwork}
                </Fact>
                <Fact
                    icon={<Clock className="size-3.5" />}
                    label="Last report"
                    href={network}
                    detail={
                        server.daemonVersion
                            ? `version ${server.daemonVersion}`
                            : null
                    }
                >
                    <TimeAgo value={server.lastSeenAt} fallback="Never" />
                </Fact>
                {hardening && (
                    <Fact
                        icon={<ShieldCheck className="size-3.5" />}
                        label="Basic hardening"
                        href={docs('servers/basic-hardening')}
                        external
                        detail={hardening.detail}
                    >
                        {hardening.value}
                    </Fact>
                )}
            </ul>
        </Section>
    );
}
