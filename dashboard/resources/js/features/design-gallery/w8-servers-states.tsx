import { MeshLoggedOut } from '@/features/servers/server-links';
import type { ReactNode } from 'react';
import { FleetCard } from '@/features/servers/fleet-card';
import { NetworkIssues, TrafficEntry } from '@/features/servers/network-issues';
import {
    OfflineCallout,
    RevokedNote,
    ServerAttention,
} from '@/features/servers/server-attention';
import { ServerGlance } from '@/features/servers/server-glance';
import { ServerHealth } from '@/features/servers/server-health';
import { ServerRuntime } from '@/features/servers/server-runtime';

/**
 * W8 (D123): the server page states of the UX sweep. An offline server's
 * callout (a short outage leads with what to check, a long one with
 * Replace), the revoked note, "Needs attention", Health as one line (all
 * pass, problems, out of date), capabilities as a summary (all work, one
 * too broad), offline fleet cards by age and the Servers page's calm
 * traffic line with one network issue, and Server summary with the basic
 * hardening (D164). Sample data; buttons post nowhere.
 */

export const title = 'Servers: offline, health, capabilities, attention';

const now = Date.now();
const ago = (seconds: number) => new Date(now - seconds * 1000).toISOString();

const device: App.Data.Servers.DeviceData = {
    kind: 'cloud',
    detected: 'cloud',
    overridden: false,
    model: null,
    provider: null,
    providerName: 'Hetzner',
    virtualized: true,
};

const specs: App.Data.Servers.ServerSpecsData = {
    cpus: 4,
    memoryMb: 8192,
    diskTotalMb: 163_840,
    arch: 'amd64',
    cpuModel: null,
    osName: 'Ubuntu 24.04',
};

function detail(
    patch: Partial<App.Data.Servers.ServerDetailData>,
): App.Data.Servers.ServerDetailData {
    return {
        id: 'srv_gallery',
        name: 'fra-2',
        status: 'offline',
        roles: ['runtime'],
        isControlPlane: false,
        daemonVersion: '0.1.6',
        protocolVersion: 'v1',
        signingKeyFingerprint: null,
        facts: {
            hostname: 'fra-2',
            os: 'linux',
            arch: 'amd64',
            cpus: 4,
            memoryMb: 8192,
            hardware: null,
        },
        desiredVersion: 12,
        observedVersion: 12,
        lastSeenAt: ago(26 * 86_400),
        enrolledAt: ago(60 * 86_400),
        approvedAt: ago(60 * 86_400),
        revokedAt: null,
        canApprove: false,
        canRevoke: true,
        device,
        location: null,
        specs,
        canUpdateAppearance: true,
        openAlerts: [],
        notices: [],
        ...patch,
    };
}

function card(
    patch: Partial<App.Data.Servers.ServerData>,
): App.Data.Servers.ServerData {
    return {
        id: 'srv_gallery',
        name: 'fra-2',
        status: 'offline',
        roles: ['runtime'],
        isControlPlane: false,
        daemonVersion: '0.1.6',
        lastSeenAt: ago(26 * 86_400),
        mesh: null,
        workloads: 6,
        device,
        location: null,
        specs,
        openAlerts: [],
        refused: null,
        ...patch,
    };
}

const command =
    'curl -fsSL https://dash.example.com/install/server.sh | sudo sh';

const check = (
    key: string,
    label: string,
    state: App.Enums.HealthCheckState,
    value: string,
    checkDetail: string | null = null,
): App.Data.Servers.HealthCheckData => ({
    key,
    label,
    state,
    value,
    detail: checkDetail,
    href: null,
    action: null,
    summary: null,
});

const okChecks = [
    check('report', 'Host check', 'ok', '20 seconds ago'),
    check('disk', 'Disk', 'ok', '73 GB free of 160 GB (54%)'),
    check('memory', 'Memory', 'ok', '2.3 GB available of 7.8 GB'),
    check('load', 'Load', 'ok', '0.42 (5 min) on 4 CPUs'),
    check('clock', 'Clock', 'ok', 'In sync with the dashboard'),
];

const healthy: App.Data.Servers.ServerHealthData = {
    state: 'ok',
    collectedAt: ago(20),
    stale: false,
    checks: okChecks,
};

const problems: App.Data.Servers.ServerHealthData = {
    state: 'warning',
    collectedAt: ago(20),
    stale: false,
    checks: [
        check(
            'disk',
            'Disk',
            'warning',
            '9.1 GB free of 160 GB (6%)',
            'The disk is almost full. Free space now removes unused images.',
        ),
        ...okChecks.filter((row) => row.key !== 'disk'),
    ],
};

const stale: App.Data.Servers.ServerHealthData = {
    state: 'unknown',
    collectedAt: ago(26 * 86_400),
    stale: true,
    checks: okChecks.map((row) => ({ ...row, state: 'unknown' })),
};

const runtime: App.Data.Servers.ServerRuntimeData = {
    docker: 'rootful',
    guard: true,
    capabilities: [],
    reportedAt: ago(60),
    hostOs: 'linux',
    engine: 'docker-engine',
    buildPlatforms: ['linux/amd64'],
    hostInspectionUntil: null,
    swarm: null,
};

const capabilities = (
    access: App.Enums.Servers.CapabilityState,
): App.Data.Servers.CapabilityRowData[] =>
    (
        [
            'dockerAccess',
            'edgePorts',
            'clientAddresses',
            'firewall',
            'mesh',
            'portDiscovery',
            'workloads',
            'builds',
        ] as const
    ).map((name) => ({
        name,
        state: name === 'dockerAccess' ? access : 'full',
        explanation: null,
    }));

const hints: App.Data.Servers.RoleHintData[] = [
    {
        id: 'only-edge',
        tone: 'info',
        title: 'All public traffic enters through this server',
        body: 'To share it, turn on Serve traffic on another server with a public address, then point DNS at both.',
        docs: 'servers/high-availability-ingress',
    },
];

const retired: App.Data.Servers.RetiredVolumeData[] = [
    {
        id: 'vol_gallery',
        label: 'postgres in shop / staging',
        name: 'lr-vol-gallery',
        mountPath: '/var/lib/postgresql/data',
        reason: 'environment_deleted',
        status: 'retained',
        retainUntil: ago(-7 * 86_400),
        needsConfirmation: true,
        confirmedAt: null,
        requestedAt: null,
        deletedAt: null,
        message: null,
        storage: 'data-disk',
        server: null,
    },
];

const mesh: App.Data.Servers.MeshOverviewData = {
    enabled: true,
    mode: 'embedded',
    builtInAvailable: true,
    canManage: true,
    loginServer: null,
    error: 'headscale: connection refused',
    errorAt: ago(180),
    enabledAt: ago(30 * 86_400),
};

const edgeOverview: App.Data.Ingress.EdgeOverviewData = {
    edges: 1,
    singlePointOfFailure: true,
    servers: 3,
    singleServer: false,
    degradedStorage: [],
    guideUrl: '#',
};

const serverMesh: App.Data.Servers.ServerMeshData = {
    state: 'connected',
    ip: '100.64.0.4',
    pathToControlPlane: 'direct',
    message: null,
    checkedAt: ago(60),
    needsHelp: false,
};

const hardening: Record<string, App.Data.Servers.ServerHardeningData> = {
    on: {
        securityUpdates: 'on',
        fail2ban: 'on',
        value: 'Security updates and fail2ban on',
        detail: null,
    },
    partial: {
        securityUpdates: 'on',
        fail2ban: 'off',
        value: 'Security updates on, fail2ban off',
        detail: null,
    },
    old: {
        securityUpdates: null,
        fail2ban: null,
        value: 'Unknown',
        detail: 'Update launchroom on this server to see it',
    },
};

function Glance({ state }: { state: keyof typeof hardening }) {
    return (
        <ServerGlance
            server={detail({ status: 'online', lastSeenAt: ago(20) })}
            edge={null}
            mesh={serverMesh}
            peers={[]}
            unconnected={[]}
            hardening={hardening[state]}
        />
    );
}

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-small text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

export default function W8ServersStates() {
    return (
        <div id="servers" className="flex flex-col gap-10">
            <State label="Offline 26 days: Replace leads">
                <OfflineCallout
                    server={detail({})}
                    command={command}
                    canReplace
                />
            </State>
            <State label="Offline: the data is still there">
                <div id="server-rescue">
                    <OfflineCallout
                        server={detail({ lastSeenAt: ago(20 * 60) })}
                        command={command}
                        canReplace
                        canRescue
                        rescues={[
                            {
                                kind: 'service',
                                id: 'ins_1',
                                name: 'postgres',
                                storage: 'office-nas',
                                server: 'fra-3',
                                services: ['postgres'],
                            },
                            {
                                kind: 'disk',
                                id: 'sto_1',
                                name: 'data-disk',
                                storage: 'data-disk',
                                server: null,
                                services: ['mysql', 'uploads'],
                            },
                        ]}
                    />
                </div>
            </State>
            <State label="Offline 20 minutes: what to check first">
                <OfflineCallout
                    server={detail({ lastSeenAt: ago(20 * 60) })}
                    command={command}
                    canReplace
                />
            </State>
            <State label="Revoked and replaced">
                <RevokedNote
                    server={detail({
                        status: 'revoked',
                        revokedAt: ago(34 * 86_400),
                    })}
                    replacedBy="fra-3"
                />
            </State>
            <State label="Needs attention, right under the hero">
                <ServerAttention
                    server={detail({ status: 'online' })}
                    retiredVolumes={retired}
                    hints={hints}
                />
            </State>
            <div className="grid gap-8 lg:grid-cols-3">
                <State label="Health: all checks pass">
                    <ServerHealth health={healthy} />
                </State>
                <State label="Health: one check needs attention">
                    <ServerHealth health={problems} />
                </State>
                <State label="Health: offline, last host check">
                    <ServerHealth health={stale} serverDown />
                </State>
            </div>
            <State label="Server summary: basic hardening on">
                <Glance state="on" />
            </State>
            <State label="Server summary: fail2ban off">
                <Glance state="partial" />
            </State>
            <State label="Server summary: an older launchroom on the server">
                <Glance state="old" />
            </State>
            <div className="grid gap-8 lg:grid-cols-2">
                <State label="Capabilities: one too broad, with its fix">
                    <ServerRuntime
                        runtime={runtime}
                        capabilities={capabilities('degraded')}
                        fixCommand={command}
                    />
                </State>
                <State label="Capabilities: all work">
                    <ServerRuntime
                        runtime={runtime}
                        capabilities={capabilities('full')}
                    />
                </State>
            </div>
            <div className="grid gap-6 md:grid-cols-2">
                <State label="Offline card, 26 days: Replace first">
                    <FleetCard server={card({})} canReplace />
                </State>
                <State label="Offline card, 20 minutes: what to check">
                    <FleetCard
                        server={card({ lastSeenAt: ago(20 * 60) })}
                        canReplace
                    />
                </State>
            </div>
            <State label="Logged out of the private network">
                <MeshLoggedOut
                    serverId="srv_1"
                    serverName="hel-1"
                    mesh={{
                        ...serverMesh,
                        state: 'error',
                        needsHelp: true,
                        message: 'waiting for a mesh key from the dashboard',
                    }}
                    canManage
                />
            </State>
            <State label="Servers page, under the cards">
                <TrafficEntry
                    edgeOverview={edgeOverview}
                    servers={[
                        card({
                            name: 'fra-1',
                            status: 'online',
                            roles: ['edge', 'runtime'],
                        }),
                    ]}
                />
                <NetworkIssues
                    mesh={mesh}
                    edgeOverview={edgeOverview}
                    canManageIngress
                />
            </State>
        </div>
    );
}
