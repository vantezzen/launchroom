import { Head, Link, usePage } from '@inertiajs/react';
import { Ban, ShieldCheck } from 'lucide-react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import { EmptyState } from '@/components/patterns/empty-state';
import { Page } from '@/components/patterns/page';
import { PillTabs } from '@/components/patterns/pill-tabs';
import { Section } from '@/components/patterns/section';
import { TopBarActions } from '@/components/patterns/top-bar';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { ServerCharts } from '@/features/metrics/server-charts';
import { TypedConfirm } from '@/features/moves/typed-confirm';
import { RemovePendingButton } from '@/features/servers/remove-pending';
import { roleLabels } from '@/features/servers/server-status';
import { vocabulary } from '@/lib/vocabulary';
import { RetiredVolumes } from '@/features/servers/retired-volumes';
import {
    EdgeTraffic,
    ServerConnection,
} from '@/features/servers/server-connection';
import { DiskPressure, ServerDisk } from '@/features/servers/server-disk';
import { ServerGlance } from '@/features/servers/server-glance';
import { ServerHealth } from '@/features/servers/server-health';
import { ServerHero } from '@/features/servers/server-hero';
import { ServerLinks } from '@/features/servers/server-links';
import { IngressSwitchCard } from '@/features/servers/ingress-switch-card';
import { PublicEntryNotice } from '@/features/servers/public-entry';
import { ServerNotices } from '@/features/servers/server-notices';
import {
    ServerTestOffer,
    ServerTestSection,
} from '@/features/servers/server-test';
import { CpuStealNotice } from '@/features/servers/cpu-steal-notice';
import { ServerRoles } from '@/features/servers/server-roles';
import { ServerRuntime } from '@/features/servers/server-runtime';
import { ServerSettings } from '@/features/servers/server-settings';
import { hasUsage, ServerUsage } from '@/features/servers/server-usage';
import { WhatRunsHere } from '@/features/servers/what-runs-here';
import {
    OfflineCallout,
    RevokedNote,
    ServerAttention,
} from '@/features/servers/server-attention';
import { SmallServerHint } from '@/features/servers/small-server-hint';
import {
    ServerMetricsLiveUpdates,
    useServerMetrics,
} from '@/features/servers/use-server-metrics';
import { useObserveScope } from '@/hooks/use-observe-scope';
import { RANGE_SETS } from '@/lib/observe-scope';
import { edit as moveLaunchroom } from '@/routes/move';
import {
    approve,
    index,
    move as moveRoute,
    replace as replaceRoute,
    revoke,
    show,
    tab as tabRoute,
} from '@/routes/servers';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';

/**
 * Every tab gets the hero's props; the rest only arrive on the tab that
 * shows them (ServerController::show), `meshPeers` deferred.
 */
type Props = {
    tab: App.Enums.ServerTab;
    server: App.Data.Servers.ServerDetailData;
    mesh: App.Data.Servers.ServerMeshData;
    /** Overview. */
    health?: App.Data.Servers.ServerHealthData;
    /** Overview: what takes the disk and "Free space now"; null for a revoked server. */
    disk?: App.Data.Servers.ServerDiskData | null;
    /** Overview (deferred): services that fill up one of its disks, and where they could go (D170). */
    storageSuggestions?: App.Data.Storage.StorageSuggestionData[];
    /** Overview (deferred): memory freed by hibernation (docs/24 §13.5). */
    hibernation?: App.Data.Hibernation.ServerHibernationData | null;
    /** Overview, Server summary: automatic security updates and fail2ban (D164); null on a Mac. */
    hardening?: App.Data.Servers.ServerHardeningData | null;
    /** Overview: CPU other customers of the host take; a notice when sustained (D168). */
    steal?: App.Data.Servers.HostStealData | null;
    /** Overview: "Test this server", its one-time offer and the last result (D168). */
    serverTest?: App.Data.Servers.ServerTestData | null;
    /** Overview: "Switch this server", installed beside another proxy (D141). */
    ingressSwitch?: App.Data.Servers.IngressSwitchViewData | null;
    /** Overview, Settings. */
    retiredVolumes?: App.Data.Servers.RetiredVolumeData[];
    /** Deferred on Overview. */
    placement?: App.Data.Servers.ServerPlacementData;
    roleHints?: App.Data.Servers.RoleHintData[];
    /** Overview, Settings: "This server is small" (docs/08 §14). */
    smallServerHint?: App.Data.Servers.SmallServerHintData | null;
    /** Overview, Network (deferred). */
    meshPeers?: App.Data.Servers.MeshPeerData[];
    /** Overview, Network (deferred with meshPeers): the team's servers it has no link to yet. */
    meshUnconnected?: string[];
    /** Overview, Network: the installer once more (no join token); null without the right to change the server. */
    reconnectCommand?: string | null;
    /** Network: why joining the private network is stuck (owners only). */
    meshCoordinatorError?: string | null;
    /** Network. */
    measureLinks?: boolean;
    runtime?: App.Data.Servers.ServerRuntimeData | null;
    capabilities?: App.Data.Servers.CapabilityRowData[];
    /** Offline: services another server can run with their data as it is. */
    rescues?: App.Data.Storage.DataRescueData[];
    canRescue?: boolean;
    /** Settings. */
    canUpdateRoles?: boolean;
    /** Roles this machine can't take, with the reason (D53). */
    roleLimits?: Partial<Record<App.Enums.ServerRole, string>>;
    canConfirmVolumeDeletion?: boolean;
    replace: {
        available: boolean;
        canView: boolean;
        replacedBy: string | null;
        replacedAt: string | null;
    };
    edge: App.Data.Ingress.EdgeIngressStatusData | null;
    teamId: string;
    /** Can the internet reach the team's traffic (D151). */
    publicEntry?: App.Data.Servers.PublicEntryData | null;
};

function ApprovalCallout({
    server,
}: {
    server: App.Data.Servers.ServerDetailData;
}) {
    return (
        <div className="flex flex-col gap-4 rounded-xl border bg-card p-6 shadow-card sm:flex-row sm:items-center">
            <ShieldCheck
                className="size-5 shrink-0 text-signal"
                aria-hidden="true"
            />
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <p className="type-body font-medium">
                    {server.name} is waiting for your approval.
                </p>
                <p className="type-small text-muted-foreground">
                    Compare this key with the “identity ready” line on the
                    server first:{' '}
                    <code className="type-mono-small break-all text-foreground">
                        {server.signingKeyFingerprint}
                    </code>
                </p>
            </div>
            <ConfirmAction
                trigger="Approve"
                title={`Approve ${server.name}?`}
                description="It starts receiving apps and tasks from this dashboard right away."
                confirmLabel="Approve server"
                form={approve.form(server.id)}
            />
        </div>
    );
}

/** Resources lives on Overview under "More charts" (U36); its URL redirects there. */
const TAB_LABELS: Record<App.Enums.ServerTab, string> = {
    overview: 'Overview',
    resources: 'Charts',
    network: 'Network',
    settings: 'Settings',
};

/**
 * "More charts" under the Usage tiles: every host chart of the range,
 * opened by itself when an old Resources link (alerts) lands on #charts.
 */
function MoreCharts({
    metrics,
    range,
}: {
    metrics: Parameters<typeof ServerCharts>[0]['metrics'];
    range: Parameters<typeof ServerCharts>[0]['range'];
}) {
    const [open, setOpen] = useState(
        () =>
            typeof window !== 'undefined' && window.location.hash === '#charts',
    );

    return (
        <div id="charts" className="flex scroll-mt-20 flex-col gap-6">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className="inline-flex w-fit items-center gap-1 rounded-md type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
            >
                <ChevronRight
                    aria-hidden="true"
                    className={`size-3.5 transition-transform duration-fast ${open ? 'rotate-90' : ''}`}
                />
                {open ? 'Fewer charts' : 'More charts'}
            </button>
            {open && <ServerCharts metrics={metrics} range={range} />}
        </div>
    );
}

/** What runs on a server, per project environment ("shop / production, 3 replicas"). */
function placedHere(
    placement: App.Data.Servers.ServerPlacementData | undefined,
): string[] {
    const byEnv = new Map<string, number>();

    for (const workload of placement?.workloads ?? []) {
        const key = `${workload.projectName} / ${workload.environmentName}`;
        byEnv.set(key, (byEnv.get(key) ?? 0) + 1);
    }

    return [...byEnv].map(
        ([name, replicas]) =>
            `${name}, ${replicas} ${replicas === 1 ? 'replica' : 'replicas'}`,
    );
}

/** The first `max` entries, then "and 3 more project environments". */
function capped(items: string[], max: number, nouns: string): string[] {
    if (items.length <= max) {
        return items;
    }

    const rest = items.length - (max - 1);

    return [...items.slice(0, max - 1), `and ${rest} more ${nouns}`];
}

function DangerZone({
    server,
    placement,
    edge,
}: {
    server: App.Data.Servers.ServerDetailData;
    placement?: App.Data.Servers.ServerPlacementData;
    edge: App.Data.Ingress.EdgeIngressStatusData | null;
}) {
    if (!server.canRevoke) {
        return null;
    }

    if (server.status === 'pending_approval') {
        return (
            <SettingsCard id="danger" title="Danger zone">
                <SettingsRow
                    label={`Remove ${server.name}`}
                    description="It was never approved and runs nothing. Its key stops working."
                >
                    <RemovePendingButton
                        target={{
                            kind: 'server',
                            id: server.id,
                            name: server.name,
                        }}
                    />
                </SettingsRow>
            </SettingsCard>
        );
    }

    const apps = placedHere(placement);
    const volumes = placement?.volumes ?? [];
    const routes = edge?.routes ?? 0;
    const occupied = apps.length > 0 || volumes.length > 0;
    const canMove =
        occupied && !server.isControlPlane && server.status !== 'revoked';

    return (
        <SettingsCard id="danger" title="Danger zone">
            <MoveRow server={server} />
            <SettingsRow
                label={`Revoke ${server.name}`}
                description={
                    server.isControlPlane
                        ? 'This is the dashboard’s own server. Revoking it stops every app on it and cuts the dashboard off from the machine it runs on. To change machines, use Move instead.'
                        : 'Its key is rejected immediately. To bring it back, add it again with a new install command.'
                }
            >
                <TypedConfirm
                    trigger="Revoke"
                    title={`Revoke ${server.name}?`}
                    object={{
                        name: server.name,
                        detail: server.roles
                            .map((role) => roleLabels[role])
                            .join(', '),
                    }}
                    goesHeading="Stops here"
                    goes={[
                        ...capped(apps, 5, 'project environments'),
                        ...capped(
                            volumes.map((volume) => `${volume}, with its data`),
                            4,
                            'services with data',
                        ),
                        ...(routes > 0
                            ? [
                                  `Public traffic for ${routes} ${routes === 1 ? 'address' : 'addresses'} no longer enters here`,
                              ]
                            : []),
                        'Its key, which can’t be restored',
                    ]}
                    description={
                        <span className="text-status-error">
                            {server.isControlPlane
                                ? 'The dashboard loses its own server: apps here stop and the dashboard can’t deploy to it again.'
                                : occupied
                                  ? 'Apps here stop until they run somewhere else.'
                                  : 'It stops receiving apps and tasks.'}
                        </span>
                    }
                    secondary={
                        canMove ? (
                            <p className="type-small text-muted-foreground">
                                To keep them running, move them first.{' '}
                                <Link
                                    href={moveRoute(server.id)}
                                    className="text-foreground underline underline-offset-4"
                                >
                                    Move to another server
                                </Link>
                            </p>
                        ) : undefined
                    }
                    expected={server.name}
                    confirmLabel="Revoke server"
                    form={revoke.form(server.id)}
                    destructive
                />
            </SettingsRow>
        </SettingsCard>
    );
}

/**
 * "Move to another server" (docs/14 §13.2); the dashboard's own server
 * moves with Settings → Move launchroom (instance owners).
 */
function MoveRow({ server }: { server: App.Data.Servers.ServerDetailData }) {
    const { auth } = usePage().props;

    if (server.status === 'revoked') {
        return null;
    }

    if (server.isControlPlane) {
        return auth.user?.isInstanceOwner === true ? (
            <SettingsRow
                label="Move launchroom to a new server"
                description="The dashboard and everything on this server move to another machine, without losing data."
            >
                <Button asChild variant="outline">
                    <Link href={moveLaunchroom()}>Move</Link>
                </Button>
            </SettingsRow>
        ) : null;
    }

    return (
        <SettingsRow
            label="Move to another server"
            description="Moves everything on this server to another one. Apps keep running, and databases and volumes stop briefly while they are copied."
        >
            <Button asChild variant="outline">
                <Link href={moveRoute(server.id)}>Move</Link>
            </Button>
        </SettingsRow>
    );
}

/** Network → Public traffic for a server that doesn't take any. */
function NoPublicTraffic({
    serverId,
    entryName = null,
}: {
    serverId: string;
    /** The public server in front that took the traffic (D151). */
    entryName?: string | null;
}) {
    return (
        <Section title="Public traffic">
            <div className="flex flex-col gap-1 rounded-xl border bg-card px-6 py-5 shadow-card">
                <p className="type-body">This server doesn’t serve traffic.</p>
                <p className="type-small text-muted-foreground">
                    Requests to your apps enter through{' '}
                    {entryName ?? 'your other servers'} and reach this one over
                    the private network. Turn on{' '}
                    <Link
                        href={`${tabRoute({ server: serverId, tab: 'settings' }).url}#roles`}
                        className="text-foreground underline underline-offset-4"
                    >
                        Serve traffic
                    </Link>{' '}
                    to make it an entry point too.
                </p>
            </div>
        </Section>
    );
}

export default function ShowServer({
    tab,
    server,
    health,
    disk = null,
    storageSuggestions = [],
    hibernation = null,
    ingressSwitch = null,
    hardening = null,
    steal = null,
    serverTest = null,
    retiredVolumes,
    canConfirmVolumeDeletion,
    mesh,
    meshPeers,
    meshUnconnected,
    reconnectCommand = null,
    meshCoordinatorError = null,
    measureLinks,
    runtime,
    capabilities,
    placement,
    canUpdateRoles,
    roleLimits,
    roleHints,
    smallServerHint = null,
    replace,
    rescues,
    canRescue,
    edge,
    teamId,
    publicEntry = null,
}: Props) {
    // The observe scope's range (lib/observe-scope.ts): kept in the URL,
    // so an alert's `?range=1h` and the project pages agree.
    const { range, setRange } = useObserveScope(RANGE_SETS.resources);
    const revoked = server.status === 'revoked';
    const down = vocabulary.ServerStatus[server.status].isDown;
    // Usage tiles and "More charts" share one query and range.
    const metrics = useServerMetrics(server.id, range);
    const usage = !revoked && hasUsage(metrics.data);
    // An offline server's numbers are from its last report (U36).
    const asOf = down ? server.lastSeenAt : null;
    const barRef = useRef<HTMLDivElement>(null);

    // Switching tabs keeps the scroll position; from far down a long tab,
    // the new tab starts at the tab bar instead of mid-page.
    useEffect(() => {
        const bar = barRef.current;

        if (bar && bar.getBoundingClientRect().top < 0) {
            bar.scrollIntoView({ block: 'start' });
        }
    }, [tab]);

    const tabs: App.Enums.ServerTab[] = ['overview', 'network', 'settings'];

    return (
        <>
            <Head title={`${TAB_LABELS[tab]} - ${server.name}`} />
            <ServerMetricsLiveUpdates team={teamId} />

            <TopBarActions>
                {replace.replacedBy !== null && replace.canView && (
                    <Button asChild variant="ghost" size="sm">
                        <Link href={replaceRoute(server.id)}>
                            Replacement details
                        </Link>
                    </Button>
                )}
                {replace.available && tab !== 'overview' && (
                    <Button asChild size="sm">
                        <Link href={replaceRoute(server.id)}>
                            Replace server
                        </Link>
                    </Button>
                )}
            </TopBarActions>

            <Page className="gap-12">
                <div className="flex flex-col gap-8">
                    <ServerHero
                        server={server}
                        replacedBy={replace.replacedBy}
                        overview={tab === 'overview'}
                    />

                    {server.canApprove && <ApprovalCallout server={server} />}

                    {/* What happened and what needs the owner: Overview only, right under the hero (U36). */}
                    {tab === 'overview' && (
                        <>
                            {down && (
                                <OfflineCallout
                                    server={server}
                                    command={reconnectCommand}
                                    canReplace={replace.available}
                                    rescues={rescues}
                                    canRescue={canRescue}
                                />
                            )}
                            {revoked && (
                                <RevokedNote
                                    server={server}
                                    replacedBy={replace.replacedBy}
                                />
                            )}
                            {ingressSwitch && !revoked && (
                                <IngressSwitchCard
                                    serverId={server.id}
                                    view={ingressSwitch}
                                />
                            )}
                            {!revoked && (
                                <PublicEntryNotice
                                    serverId={server.id}
                                    entry={publicEntry}
                                />
                            )}
                            <ServerNotices
                                notices={server.notices}
                                diskHref={`${show(server.id).url}#disk`}
                            />
                            {disk && !down && <DiskPressure disk={disk} />}
                            {!revoked && (
                                <CpuStealNotice
                                    serverId={server.id}
                                    serverName={server.name}
                                    steal={steal}
                                    canMove={server.canUpdateAppearance}
                                />
                            )}
                            <ServerAttention
                                server={server}
                                retiredVolumes={retiredVolumes ?? []}
                                hints={revoked ? [] : (roleHints ?? [])}
                            />
                            {smallServerHint && !revoked && (
                                <SmallServerHint hint={smallServerHint} />
                            )}
                            {!revoked && (
                                <ServerTestOffer
                                    serverId={server.id}
                                    serverName={server.name}
                                    test={serverTest}
                                />
                            )}
                        </>
                    )}

                    <div ref={barRef} className="scroll-mt-4 border-b pb-3">
                        <PillTabs
                            label={`${server.name} pages`}
                            scroll
                            preserve
                            tabs={tabs.map((key) => ({
                                label: TAB_LABELS[key],
                                href:
                                    key === 'overview'
                                        ? show(server.id).url
                                        : tabRoute({
                                              server: server.id,
                                              tab: key,
                                          }).url,
                                active: key === tab,
                            }))}
                        />
                    </div>
                </div>

                {tab === 'overview' && !revoked && (
                    <>
                        {usage && (
                            <ServerUsage
                                metrics={metrics.data}
                                specs={server.specs}
                                range={range}
                                onRangeChange={setRange}
                            >
                                <MoreCharts
                                    metrics={metrics.data}
                                    range={range}
                                />
                            </ServerUsage>
                        )}

                        {disk && (
                            <ServerDisk
                                serverId={server.id}
                                disk={disk}
                                suggestions={storageSuggestions}
                                showTotal={!usage}
                                asOf={asOf}
                            />
                        )}

                        <div className="grid gap-12 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] lg:gap-8">
                            {placement === undefined ? (
                                <Section title="Services">
                                    <Skeleton className="h-64 rounded-xl" />
                                </Section>
                            ) : (
                                <WhatRunsHere
                                    placement={placement}
                                    metrics={metrics.data}
                                    cores={server.specs?.cpus ?? null}
                                    hibernation={hibernation}
                                />
                            )}
                            {health && (
                                <ServerHealth
                                    health={health}
                                    serverDown={down}
                                />
                            )}
                        </div>

                        <ServerTestSection
                            serverId={server.id}
                            test={serverTest}
                        />

                        <ServerGlance
                            server={server}
                            edge={edge}
                            mesh={mesh}
                            peers={meshPeers}
                            unconnected={meshUnconnected}
                            hardening={hardening}
                            asOf={asOf}
                        />
                    </>
                )}

                {tab === 'network' && (
                    <>
                        {!revoked && (
                            <PublicEntryNotice
                                serverId={server.id}
                                entry={publicEntry}
                            />
                        )}
                        {edge !== null ? (
                            <EdgeTraffic edge={edge} />
                        ) : (
                            !revoked && (
                                <NoPublicTraffic
                                    serverId={server.id}
                                    entryName={
                                        publicEntry?.entryStatus === 'moved'
                                            ? (publicEntry.entry?.name ?? null)
                                            : null
                                    }
                                />
                            )
                        )}

                        {!revoked && (
                            <ServerLinks
                                serverId={server.id}
                                canManage={canUpdateRoles ?? false}
                                serverName={server.name}
                                peers={meshPeers}
                                measuring={measureLinks ?? true}
                                mesh={mesh}
                                coordinatorError={meshCoordinatorError}
                            />
                        )}

                        {!(revoked && !runtime) && (
                            <ServerRuntime
                                runtime={runtime ?? null}
                                capabilities={capabilities ?? []}
                                fixCommand={reconnectCommand}
                            />
                        )}

                        <ServerConnection
                            server={server}
                            mesh={mesh}
                            replacedBy={replace.replacedBy}
                            runtime={runtime ?? null}
                        />
                    </>
                )}

                {tab === 'settings' && (
                    <div className="flex flex-col gap-10">
                        {!revoked && placement && (
                            <ServerRoles
                                serverId={server.id}
                                name={server.name}
                                roles={server.roles}
                                workloads={placement.workloads.length}
                                canUpdate={canUpdateRoles ?? false}
                                hints={roleHints ?? []}
                                limits={roleLimits ?? {}}
                            />
                        )}

                        {!revoked && placement && (
                            <ServerSettings
                                server={server}
                                placement={placement}
                            />
                        )}

                        {retiredVolumes && retiredVolumes.length > 0 && (
                            <Section
                                id="storage"
                                className="scroll-mt-20"
                                title="Storage"
                            >
                                <RetiredVolumes
                                    serverId={server.id}
                                    volumes={retiredVolumes}
                                    canConfirm={
                                        canConfirmVolumeDeletion ?? false
                                    }
                                />
                            </Section>
                        )}

                        {revoked && (retiredVolumes ?? []).length === 0 && (
                            <EmptyState icon={Ban}>
                                {server.name} was revoked. There is nothing left
                                to set up here.
                            </EmptyState>
                        )}

                        <DangerZone
                            server={server}
                            placement={placement}
                            edge={edge}
                        />
                    </div>
                )}
            </Page>
        </>
    );
}

/** Servers / server-2: on phones the app bar shows the server's name with a way back (U41). */
ShowServer.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: props.server.name, href: show(props.server.id) },
    ],
});
