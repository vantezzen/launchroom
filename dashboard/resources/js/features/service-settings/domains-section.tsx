import { Link } from '@inertiajs/react';
import { Globe, Plus } from 'lucide-react';
import { useState } from 'react';
import { Callout } from '@/components/patterns/callout';
import { EmptyState } from '@/components/patterns/empty-state';
import { LearnMore } from '@/components/patterns/learn-more';
import { DeviceImage } from '@/components/devices';
import { Button } from '@/components/ui/button';
import { AddDomainDialog } from '@/features/domains/add-domain-dialog';
import { DomainCard } from '@/features/domains/domain-card';
import { DomainRouting } from '@/features/domains/domain-routing';
import { ProtectionLine } from '@/features/domains/protection-line';
import { summarizeDomains } from '@/features/domains/domain-steps';
import { SetUpDnsBulk } from '@/features/domains/set-up-dns';
import { deviceKind, deviceStatus } from '@/features/servers/format';
import { PublicEntryDomainNotice } from '@/features/servers/public-entry';
import { ServerStatus } from '@/features/servers/server-status';
import { useLiveProps } from '@/hooks/use-live-props';
import services from '@/routes/projects/services';
import { SettingsPage, useSettingsPage } from './section';
import type { SettingsContext } from './settings-context';

export { CheckFreshness, DnsRecords } from '@/features/domains/dns-setup';
export { DomainPath } from '@/features/domains/domain-steps';

type Domain = App.Data.Canvas.DomainData;

/**
 * The servers that serve traffic, under the domain cards: a title and one
 * muted sentence, then one tile per server (device render with its LED in
 * a recessed 16:10 well, name, status). Wraps to as many columns as fit.
 */
export function TrafficServers({
    servers,
}: {
    servers: App.Data.Canvas.EdgeServerData[];
}) {
    const one = servers.length === 1;

    return (
        <section
            aria-labelledby="domain-edges-title"
            data-setting="domain-edges"
            className="flex flex-col gap-3 rounded-xl"
        >
            <div className="flex flex-col gap-0.5">
                <h4 id="domain-edges-title" className="type-label">
                    {one ? 'Serves traffic' : 'These servers serve traffic'}
                </h4>
                <p className="type-small text-muted-foreground">
                    {one
                        ? `All public traffic enters through ${servers[0].name}. Turn on Serve traffic for a second server to keep your domains up while it’s offline.`
                        : `Every domain here answers on all ${servers.length}. If one goes offline, the others keep serving.`}
                </p>
            </div>
            <ul className="grid grid-cols-1 gap-3 @md/page:grid-cols-2 @2xl/page:grid-cols-3">
                {servers.map((server) => (
                    <li
                        key={server.id}
                        className="flex min-w-0 items-center gap-3 rounded-xl border bg-card p-2.5 pr-4"
                    >
                        <span className="flex w-20 shrink-0 items-end justify-center overflow-hidden rounded-lg bg-recessed">
                            <DeviceImage
                                device={deviceKind(server)}
                                status={deviceStatus(server.status)}
                                size={80}
                            />
                        </span>
                        <span className="flex min-w-0 flex-col gap-0.5">
                            <span className="truncate type-body font-medium">
                                {server.name}
                            </span>
                            <ServerStatus
                                status={server.status}
                                className="type-small"
                            />
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** www redirects show on their target's card. */
export function visibleDomains(domains: Domain[]): Domain[] {
    return domains.filter(
        (domain) =>
            !(
                domain.redirectTo &&
                domain.hostname === `www.${domain.redirectTo}`
            ),
    );
}

/**
 * Domains (flows §9, docs/08 §16, U44): one card per domain with where a
 * request goes, the records and the provider's steps while DNS isn't there
 * yet (checked by itself, with a countdown), the www redirect and HSTS
 * switches. The summary line puts what isn't live first. Adding, removing
 * and the switches apply right away: no deploy (ApplyDomainRoutes).
 */
export function DomainsSection({ context }: { context: SettingsContext }) {
    const { settings, canUpdate, route } = context;
    const { active } = useSettingsPage();
    const waitingForCertificate = settings.domains.some(
        (domain) =>
            !domain.staged &&
            !domain.hostname.endsWith('.localhost') &&
            (domain.certificate === null ||
                domain.certificate.status === 'pending'),
    );

    useLiveProps(['panel'], {
        while: active && waitingForCertificate,
        everyMs: 5000,
    });
    const [adding, setAdding] = useState(false);
    const port = settings.deploy.port ?? settings.detected?.port ?? null;
    const domains = visibleDomains(settings.domains);
    // The edge serves a static site from its files; everything else needs a port.
    const noPort =
        port === null &&
        settings.routing !== null &&
        settings.routing.ports.length === 0 &&
        settings.staticRuntime?.servedByEdge !== true;
    const summary = summarizeDomains(domains, noPort);
    // Several domains still waiting for DNS in a zone the token covers: one plan for all (D156).
    const dnsReady = domains
        .filter(
            (domain) =>
                domain.dnsSetup === 'ready' &&
                domain.verification?.status !== 'ok',
        )
        .map((domain) => domain.id);

    return (
        <SettingsPage
            title="Domains"
            description={
                <>
                    {domains.length === 0
                        ? 'The addresses people use to reach this service.'
                        : summary.sentence}{' '}
                    Changes apply without a deploy.{' '}
                    <LearnMore page="projects/domains-and-tls" />
                </>
            }
            actions={
                canUpdate && (
                    <div className="flex flex-wrap gap-2">
                        {dnsReady.length > 1 && (
                            <SetUpDnsBulk domainIds={dnsReady} />
                        )}
                        <Button
                            data-setting="add-domain"
                            onClick={() => setAdding(true)}
                        >
                            <Plus />
                            Add domain
                        </Button>
                    </div>
                )
            }
        >
            <PublicEntryDomainNotice entry={settings.publicEntry} />
            {settings.routing?.protection && (
                <ProtectionLine
                    protection={settings.routing.protection}
                    href={settings.routing.protectionUrl}
                />
            )}
            {noPort && domains.length > 0 && (
                <Callout
                    tone="warning"
                    title="No port set, so visitors get an error"
                    actions={
                        canUpdate && (
                            <Button asChild variant="outline" size="sm">
                                <Link
                                    href={services.section({
                                        project: route[0],
                                        environment: route[1],
                                        service: route[2],
                                        section: 'deploy',
                                    })}
                                >
                                    Set port
                                </Link>
                            </Button>
                        )
                    }
                >
                    Set the port your app listens on under Deploy.
                </Callout>
            )}
            {domains.length === 0 ? (
                <EmptyState
                    icon={Globe}
                    title="No domains yet"
                    action={
                        canUpdate && (
                            <Button
                                variant="outline"
                                onClick={() => setAdding(true)}
                            >
                                <Plus /> Add domain
                            </Button>
                        )
                    }
                >
                    {port === null
                        ? 'A generated address appears once the port is known. Deploy once, or set the port under Deploy.'
                        : 'Add your own domain. launchroom takes care of HTTPS.'}
                </EmptyState>
            ) : (
                <ul data-setting="domains-list" className="flex flex-col gap-4">
                    {domains.map((domain) => (
                        <DomainCard
                            key={domain.id}
                            domain={domain}
                            route={route}
                            edges={settings.edges}
                            noPort={noPort}
                            canUpdate={canUpdate}
                        >
                            {domain.canRoute && settings.routing && (
                                <DomainRouting
                                    domain={domain}
                                    options={settings.routing}
                                    route={route}
                                    canUpdate={canUpdate}
                                />
                            )}
                        </DomainCard>
                    ))}
                </ul>
            )}
            {settings.edges.length > 0 && (
                <TrafficServers servers={settings.edges} />
            )}
            <AddDomainDialog
                route={route}
                domains={settings.domains}
                appsDomain={settings.appsDomain}
                open={adding}
                onOpenChange={setAdding}
                canCheck={canUpdate}
            />
        </SettingsPage>
    );
}
