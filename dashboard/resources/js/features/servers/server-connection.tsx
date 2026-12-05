import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { plural } from '@/lib/format';
import { Section } from '@/components/patterns/section';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { ErrorDetails } from '@/features/servers/error-details';
import { storageDegraded } from '@/features/servers/problems';
import { CommandText } from '@/features/servers/server-notices';
import { runtimeTitle } from '@/features/servers/server-runtime';

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-1">
            <dt className="type-small text-muted-foreground">{label}</dt>
            <dd className="min-w-0 type-body break-words">{children}</dd>
        </div>
    );
}

const routeStates: Record<string, { state: StatusState; label: string }> = {
    applied: { state: 'active', label: 'Served' },
    pending: { state: 'progress', label: 'Updating' },
    failed: { state: 'failed', label: 'Not updated' },
};

const storageStates: Record<
    string,
    { state: StatusState; label: string; detail?: string }
> = {
    local: {
        state: 'idle',
        label: 'Keeps its own',
        detail: 'Fine with one server serving traffic',
    },
    shared: { state: 'active', label: 'Shared with your other servers' },
    degraded: { state: 'warning', label: 'Serving a local copy' },
};

/** Public traffic on an edge: one quiet card, only for edges. */
export function EdgeTraffic({
    edge,
}: {
    edge: App.Data.Ingress.EdgeIngressStatusData;
}) {
    const routes = edge.state ? routeStates[edge.state] : undefined;
    const storage = edge.storage ? storageStates[edge.storage] : undefined;

    return (
        <Section title="Public traffic">
            <dl className="grid grid-cols-2 gap-x-6 gap-y-5 rounded-xl border bg-card p-6 shadow-card sm:grid-cols-4">
                <Fact label="Public address">
                    <span className="type-mono">
                        {edge.publicIpv4 ?? edge.publicIpv6 ?? 'Unknown'}
                    </span>
                </Fact>
                <Fact label="Addresses">
                    {routes ? (
                        <Status
                            state={routes.state}
                            label={
                                edge.state === 'applied' && edge.routes !== null
                                    ? `${plural(edge.routes, 'address', 'addresses')} served`
                                    : routes.label
                            }
                        />
                    ) : (
                        <span className="text-muted-foreground">
                            Not reported
                        </span>
                    )}
                </Fact>
                <Fact label="Certificates">
                    {storage ? (
                        <>
                            <Status
                                state={storage.state}
                                label={storage.label}
                            />
                            {storage.detail && (
                                <span className="block type-small text-muted-foreground">
                                    {storage.detail}
                                </span>
                            )}
                        </>
                    ) : (
                        <span className="text-muted-foreground">Unknown</span>
                    )}
                </Fact>
                <Fact label="Reported">
                    <TimeAgo value={edge.reportedAt} />
                </Fact>
            </dl>
            {edge.state !== 'applied' && edge.problemTitle && (
                <div className="flex flex-col gap-2 rounded-xl border bg-card px-4 py-3.5">
                    <Status
                        state={edge.state === 'pending' ? 'progress' : 'failed'}
                        label={edge.problemTitle}
                    />
                    {edge.problemDetail && (
                        <p className="type-small text-muted-foreground">
                            <CommandText text={edge.problemDetail} />
                        </p>
                    )}
                    {edge.output && (
                        <details className="group type-small">
                            <summary className="inline-flex w-fit cursor-pointer list-none items-center gap-1 rounded-md text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                                Last lines of the web server
                            </summary>
                            <pre className="mt-2 max-h-72 overflow-auto rounded-md border bg-recessed px-3 py-2 type-mono-small whitespace-pre-wrap text-foreground">
                                {edge.output}
                            </pre>
                        </details>
                    )}
                </div>
            )}
            {edge.storage === 'degraded' ? (
                <div className="flex flex-col gap-2">
                    <p className="type-small text-muted-foreground">
                        {storageDegraded}
                    </p>
                    <ErrorDetails text={edge.message} />
                </div>
            ) : (
                <ErrorDetails text={edge.message} />
            )}
        </Section>
    );
}

/**
 * Connection details (direction §9.2) on the Network tab, for support:
 * versions, keys, the desired state and its addresses. Collapsed under
 * "Technical details" (U36); the useful facts are on Overview.
 */
export function ServerConnection({
    server,
    mesh,
    replacedBy,
    runtime = null,
}: {
    server: App.Data.Servers.ServerDetailData;
    mesh: App.Data.Servers.ServerMeshData;
    replacedBy: string | null;
    /** Network tab: how the engine runs ("OrbStack on macOS") and what it builds for. */
    runtime?: App.Data.Servers.ServerRuntimeData | null;
}) {
    const [open, setOpen] = useState(false);
    const platforms = runtime?.buildPlatforms ?? [];

    return (
        <section className="flex flex-col gap-3.5">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className="inline-flex w-fit items-center gap-1.5 rounded-md type-heading focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
            >
                <ChevronRight
                    aria-hidden="true"
                    className={`size-4 text-muted-foreground transition-transform duration-fast ${open ? 'rotate-90' : ''}`}
                />
                Technical details
            </button>
            {!open ? (
                <p className="type-small text-muted-foreground">
                    Version {server.daemonVersion ?? 'unknown'}, last report{' '}
                    <TimeAgo value={server.lastSeenAt} fallback="never" />.
                    Versions, addresses and the signing key, for support.
                </p>
            ) : (
                <div className="rounded-xl border bg-card shadow-card">
                    <dl className="grid grid-cols-2 gap-x-6 gap-y-5 p-6 md:grid-cols-4">
                        <Fact label="Server version">
                            <span className="type-mono">
                                {server.daemonVersion ?? 'Unknown'}
                            </span>
                        </Fact>
                        <Fact label="Protocol">
                            <span className="type-mono">
                                {server.protocolVersion ?? 'Unknown'}
                            </span>
                        </Fact>
                        <Fact label="Last report">
                            <TimeAgo value={server.lastSeenAt} />
                        </Fact>
                        <Fact label="Desired state">
                            <span className="tabular-nums">
                                v{server.observedVersion} of v
                                {server.desiredVersion} applied
                            </span>
                        </Fact>
                        <Fact label="Hostname">
                            <span className="type-mono">
                                {server.facts.hostname ?? 'Unknown'}
                            </span>
                        </Fact>
                        <Fact label="Platform">
                            <span className="type-mono">
                                {server.facts.os ?? '?'}/
                                {server.facts.arch ?? '?'}
                            </span>
                        </Fact>
                        {runtime && (
                            <Fact label="Runs on">
                                {runtimeTitle(runtime)}
                                {platforms.length > 0 && (
                                    <span className="block type-small text-muted-foreground">
                                        Builds for {platforms.join(' and ')}
                                    </span>
                                )}
                            </Fact>
                        )}
                        <Fact label="Private address">
                            <span className="type-mono">
                                {mesh.ip ?? 'None yet'}
                            </span>
                        </Fact>
                        <Fact label="Approved">
                            <TimeAgo
                                value={server.approvedAt}
                                fallback="Not yet"
                            />
                        </Fact>
                        {server.revokedAt && (
                            <Fact label="Revoked">
                                <TimeAgo value={server.revokedAt} />
                            </Fact>
                        )}
                        {replacedBy !== null && (
                            <Fact label="Replaced by">{replacedBy}</Fact>
                        )}
                        <div className="col-span-2 md:col-span-4">
                            <Fact label="Signing key">
                                <span className="type-mono-small break-all">
                                    {server.signingKeyFingerprint ?? 'Unknown'}
                                </span>
                            </Fact>
                        </div>
                    </dl>
                </div>
            )}
        </section>
    );
}
