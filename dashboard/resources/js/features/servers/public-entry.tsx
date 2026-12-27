import { Form, Link } from '@inertiajs/react';
import { ArrowRight, Globe } from 'lucide-react';
import { DeviceImage } from '@/components/devices/device-image';
import { Callout } from '@/components/patterns/callout';
import { LearnMore, useDocsUrl } from '@/components/settings/settings-card';
import { Button } from '@/components/ui/button';
import { store as checkAgain } from '@/routes/servers/public-reach';

type Entry = App.Data.Servers.PublicEntryData;
type Ref = App.Data.Servers.PublicEntryServerData;

/** "home-1", "home-1 and nas", "home-1, nas and pi". */
function names(servers: Ref[]): string {
    const list = servers.map((s) => s.name);

    return list.length <= 1
        ? (list[0] ?? '')
        : `${list.slice(0, -1).join(', ')} and ${list[list.length - 1]}`;
}

function where(server: Ref): string {
    return server.atHome
        ? 'It’s at home behind your router'
        : 'It’s behind a router';
}

function CheckAgain({ serverId }: { serverId: string }) {
    return (
        <Form {...checkAgain.form(serverId)} options={{ preserveScroll: true }}>
            {({ processing }) => (
                <Button
                    type="submit"
                    variant="ghost"
                    size="sm"
                    disabled={processing}
                >
                    {processing ? 'Checking…' : 'Check again'}
                </Button>
            )}
        </Form>
    );
}

function AddEntryButton({ href }: { href: string }) {
    return (
        <Button asChild size="sm">
            <Link href={href}>
                Put a public server in front
                <ArrowRight aria-hidden="true" />
            </Link>
        </Button>
    );
}

/**
 * The server page's note (D151, docs/08 §14): this edge sits behind NAT
 * and the internet can't reach it, or this server is a public entry being
 * set up, or it just took the traffic. Nothing otherwise.
 */
export function PublicEntryNotice({
    serverId,
    entry,
}: {
    serverId: string;
    entry: Entry | null;
}) {
    const docs = useDocsUrl();

    if (!entry) {
        return null;
    }

    const self = entry.hidden.find((s) => s.id === serverId);

    if (self && entry.needed) {
        return (
            <Callout
                tone="warning"
                title={`${self.name} can’t be reached from the internet`}
                actions={
                    <>
                        {entry.addUrl && <AddEntryButton href={entry.addUrl} />}
                        <CheckAgain serverId={serverId} />
                        <LearnMore href={docs('servers/run-at-home')}>
                            Run launchroom at home
                        </LearnMore>
                    </>
                }
            >
                <p>
                    {where(self)}, so visitors and certificates can’t get to it
                    on port 80. Your apps keep running, but they aren’t public.
                    A small public server in front takes the traffic and passes
                    it to {self.name} over the private network.
                </p>
                {entry.candidate && (
                    <p>
                        Or turn on Serve traffic on{' '}
                        <Link
                            href={entry.candidate.url}
                            className="text-foreground underline underline-offset-4"
                        >
                            {entry.candidate.name}
                        </Link>
                        , which has a public address.
                    </p>
                )}
            </Callout>
        );
    }

    if (entry.entry?.id === serverId && entry.entryStatus !== 'moved') {
        const waiting = entry.entryStatus === 'checking';

        return (
            <Callout
                tone={waiting ? 'info' : 'warning'}
                icon={waiting ? <Globe /> : undefined}
                title={
                    waiting
                        ? `Checking that the internet reaches ${entry.entry.name}`
                        : `The internet can’t reach ${entry.entry.name} yet`
                }
                actions={<CheckAgain serverId={serverId} />}
            >
                <p>
                    {waiting
                        ? `Once it answers on port 80, it takes the traffic${entry.hidden.length > 0 ? ` of ${names(entry.hidden)}` : ''}. This takes a minute or two after it connects.`
                        : `${entry.entryError ? `The check says: ${entry.entryError}. ` : ''}Open ports 80 and 443 in your provider’s firewall. launchroom keeps checking.`}
                </p>
            </Callout>
        );
    }

    if (entry.entry?.id === serverId && entry.entryStatus === 'moved') {
        return (
            <Callout
                icon={<Globe />}
                title={`Public traffic enters through ${entry.entry.name}`}
            >
                <p>
                    Your domains point here, and requests reach your apps over
                    the private network.
                    {entry.keepsDashboard &&
                        ` ${entry.keepsDashboard} still serves the dashboard.`}
                </p>
            </Callout>
        );
    }

    return null;
}

/**
 * Add server, after a public server in front connected (D151): the check
 * from outside, then the move of the traffic.
 */
export function PublicEntryProgress({
    name,
    status,
    error,
}: {
    name: string;
    status: App.Enums.Servers.PublicEntryStatus | null;
    error: string | null;
}) {
    if (status === 'moved') {
        return (
            <Callout
                icon={<Globe />}
                title={`Public traffic enters through ${name}`}
            >
                <p>
                    Your domains’ DNS records point at it, and requests reach
                    your apps at home over the private network.
                </p>
            </Callout>
        );
    }

    if (status === 'unreachable') {
        return (
            <Callout
                tone="warning"
                title={`The internet can’t reach ${name} yet`}
            >
                <p>
                    {error ? `The check says: ${error}. ` : ''}Open ports 80 and
                    443 in your provider’s firewall. launchroom keeps checking.
                </p>
            </Callout>
        );
    }

    return (
        <Callout
            icon={<Globe />}
            title={`Checking that the internet reaches ${name}`}
        >
            <p>Once it answers on port 80, it receives public traffic.</p>
        </Callout>
    );
}

/**
 * Above a service's domains (D151): nothing serves them while every edge of
 * the team is hidden behind NAT, or a public entry is being set up.
 */
export function PublicEntryDomainNotice({ entry }: { entry: Entry | null }) {
    if (!entry) {
        return null;
    }

    if (entry.needed) {
        return (
            <Callout
                tone="warning"
                title={
                    entry.hidden.every((s) => s.atHome)
                        ? 'Your server is at home and can’t be reached from the internet'
                        : 'Your servers can’t be reached from the internet'
                }
                actions={entry.addUrl && <AddEntryButton href={entry.addUrl} />}
            >
                <p>
                    Visitors can’t open these domains, and certificates can’t be
                    issued, until a server with a public address serves them. A
                    small public server in front does that and passes requests
                    to {names(entry.hidden)}.
                </p>
            </Callout>
        );
    }

    if (entry.entry && entry.entryStatus !== 'moved') {
        return (
            <Callout icon={<Globe />} title={`Setting up ${entry.entry.name}`}>
                <p>
                    The DNS records below already point at it. It takes your
                    traffic once the internet reaches it on port 80.
                </p>
            </Callout>
        );
    }

    return null;
}

/**
 * How traffic flows with a public server in front: visitors, the public
 * server, the private network, the server at home. Device art, no chart.
 */
export function PublicEntryFlow({ home }: { home: string }) {
    return (
        <figure className="flex flex-col gap-3 rounded-xl border bg-card px-4 py-4">
            <div className="flex items-center justify-between gap-2">
                <div className="flex w-20 flex-col items-center gap-1 text-center">
                    <span className="flex size-12 items-center justify-center rounded-full border bg-background text-muted-foreground">
                        <Globe aria-hidden="true" className="size-5" />
                    </span>
                    <span className="type-small">Visitors</span>
                </div>
                <FlowArrow label="HTTPS" />
                <div className="flex w-24 flex-col items-center gap-1 text-center">
                    <DeviceImage device="cloud" size={56} />
                    <span className="type-small">Public server</span>
                </div>
                <FlowArrow label="Private network" />
                <div className="flex w-24 flex-col items-center gap-1 text-center">
                    <DeviceImage device="minipc" size={56} />
                    <span className="truncate type-small">{home}</span>
                </div>
            </div>
            <figcaption className="type-small text-muted-foreground">
                The public server holds your domains and certificates and
                reaches home over the private network. Your apps and data stay
                at home.
            </figcaption>
        </figure>
    );
}

function FlowArrow({ label }: { label: string }) {
    return (
        <div className="flex min-w-0 flex-1 flex-col items-center gap-1">
            <span className="hidden text-center text-[11px] leading-4 text-muted-foreground sm:block">
                {label}
            </span>
            <span className="relative h-px w-full bg-border-strong">
                <ArrowRight
                    aria-hidden="true"
                    className="absolute -top-[7px] -right-1 size-3.5 text-muted-foreground"
                />
            </span>
        </div>
    );
}

/**
 * Add server → Public server in front, step 2 (D151): what to rent, how
 * traffic flows, and what happens once it joins.
 */
export function PublicEntryExplainer({ entry }: { entry: Entry | null }) {
    const home = entry?.hidden ?? [];

    return (
        <div className="flex flex-col gap-4">
            <PublicEntryFlow home={home[0]?.name ?? 'Home server'} />
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                    <h3 className="type-label">Server requirements</h3>
                    <ul className="flex list-disc flex-col gap-1 pl-4 type-small text-muted-foreground">
                        <li>
                            The smallest VPS of any provider: 1 CPU, 1 GB of
                            memory, 10 GB of disk.
                        </li>
                        <li>A public IPv4 address and Linux.</li>
                        <li>Ports 80 and 443 open to the internet.</li>
                    </ul>
                    <p className="type-small text-muted-foreground">
                        That usually costs 4 to 6 euros a month.
                    </p>
                </div>
                <div className="flex flex-col gap-1.5">
                    <h3 className="type-label">After it connects</h3>
                    <p className="type-small text-muted-foreground">
                        {home.length > 0
                            ? `launchroom checks that the internet reaches it, then moves Serve traffic from ${names(home)} to it. Your domains’ DNS records point at it from then on.`
                            : 'launchroom checks that the internet reaches it, then it serves your domains. Your DNS records point at it from then on.'}
                    </p>
                    <p className="type-small text-muted-foreground">
                        If it’s down, your apps keep running at home. They can’t
                        be reached from the internet until it’s back.
                    </p>
                </div>
            </div>
        </div>
    );
}
