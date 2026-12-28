import { ArrowRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { StatusState } from '@/components/status';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { cn } from '@/lib/utils';

/**
 * A domain's state as steps (U44, D126): DNS, HTTPS, then the servers that
 * serve it, each with an icon, the status word and one quiet line, and the
 * card's overall word from them.
 */

type Domain = App.Data.Canvas.DomainData;
export type Step = { state: StatusState; title: string; detail?: ReactNode };

export function dnsStep(domain: Domain): Step {
    if (domain.kind !== 'custom') {
        return {
            state: 'active',
            title: 'Managed for you',
            detail: 'launchroom points this name at your servers.',
        };
    }

    const check = domain.verification;

    if (!check) {
        return { state: 'idle', title: 'Not checked yet' };
    }

    const when = (
        <>
            Checked <TimeAgo value={check.checkedAt} />
        </>
    );

    switch (check.status) {
        case 'ok':
            return {
                state: 'active',
                title: check.proxy
                    ? `Reached through a proxy (${check.proxy})`
                    : check.reachedOverHttp
                      ? 'Reaches your servers'
                      : 'Points at your servers',
                // The proxy's setup hint sits under the steps (ProxyNote).
                detail: when,
            };
        case 'proxied':
            return {
                state: 'warning',
                title: `Behind ${check.proxy ?? 'a proxy'}, not confirmed`,
                detail: 'Couldn’t confirm the proxy forwards to your servers.',
            };
        case 'mismatch':
            return {
                state: 'failed',
                title: 'Points somewhere else',
                detail: when,
            };
        case 'missing':
            return { state: 'warning', title: 'No record yet', detail: when };
        case 'unknown':
            return {
                state: 'warning',
                title: 'Can’t compare yet',
                detail: 'No server has a public address.',
            };
        default:
            return {
                state: 'warning',
                title: 'Check didn’t answer',
                detail: when,
            };
    }
}

export function certificateStep(domain: Domain, dnsOk: boolean): Step {
    const cert = domain.certificate;

    if (!cert) {
        if (domain.hostname.endsWith('.localhost')) {
            return {
                state: 'active',
                title: 'Local certificate',
                detail: 'Trusted on this machine',
            };
        }

        return {
            state: 'idle',
            title: dnsOk ? 'Pending' : 'Waiting for DNS',
            detail: dnsOk
                ? 'Issued on the first visit, usually within a minute'
                : 'Issued once DNS points here',
        };
    }

    if (cert.status === 'failed') {
        return {
            state: 'failed',
            title: 'Couldn’t be issued',
            detail: cert.error ? (
                <span title={cert.error}>{cert.error}</span>
            ) : undefined,
        };
    }

    if (cert.status === 'pending' && !dnsOk) {
        return {
            state: 'idle',
            title: 'Waiting for DNS',
            detail: 'Issued once DNS points here',
        };
    }

    if (cert.status === 'pending') {
        return {
            state: 'progress',
            title: 'Being issued',
            detail: cert.error
                ? `Last try: ${cert.error}`
                : 'Usually takes under a minute',
        };
    }

    if (cert.warning === 'expired' && cert.expiresAt) {
        return {
            state: 'failed',
            title: 'Expired',
            detail: (
                <>
                    Expired <TimeAgo value={cert.expiresAt} />
                </>
            ),
        };
    }

    if (cert.warning === 'expiring' && cert.expiresAt) {
        return {
            state: 'warning',
            title: 'Renewal overdue',
            detail: (
                <>
                    Expires <TimeAgo value={cert.expiresAt} />, launchroom
                    retries every hour
                </>
            ),
        };
    }

    return {
        state: 'active',
        title: cert.wildcard ? 'Wildcard certificate' : 'Certificate issued',
        detail: [
            cert.issuer ? shortIssuer(cert.issuer) : null,
            cert.expiresAt
                ? `renews before ${new Date(cert.expiresAt).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`
                : null,
        ]
            .filter(Boolean)
            .join(', '),
    };
}

/** "Let's Encrypt", "Caddy Local Authority" without the intermediate name. */
function shortIssuer(issuer: string): string {
    return issuer
        .replace(/\s*-\s*(ECC|RSA)?\s*Intermediate.*$/i, '')
        .replace(/^.*?(Let's Encrypt|ZeroSSL).*$/i, '$1');
}

export function overall(
    domain: Domain,
    dns: Step,
    cert: Step,
    noPort = false,
): { state: StatusState; label: string } {
    if (domain.staged) {
        return { state: 'staged', label: 'With the next deploy' };
    }

    if (dns.state === 'failed' || cert.state === 'failed') {
        return { state: 'failed', label: 'Needs attention' };
    }

    if (dns.state !== 'active') {
        return { state: 'warning', label: 'Waiting for DNS' };
    }

    if (cert.state === 'idle' || cert.state === 'progress') {
        return { state: 'progress', label: 'HTTPS pending' };
    }

    if (cert.state === 'warning') {
        return { state: 'warning', label: 'Renewal overdue' };
    }

    if (cert.state !== 'active') {
        return { state: cert.state, label: cert.title };
    }

    if (noPort) {
        return { state: 'warning', label: 'No port set' };
    }

    return { state: 'active', label: 'Live' };
}

/**
 * Where a request goes: DNS → HTTPS → the edge servers. One step per
 * column with an icon, the status word and one quiet line.
 */
export function DomainPath({
    steps,
}: {
    steps: { label: string; step: Step; media?: ReactNode }[];
}) {
    return (
        <ol className="grid divide-y border-t @xl/settings:grid-cols-3 @xl/settings:divide-x @xl/settings:divide-y-0">
            {steps.map(({ label, step, media }, index) => (
                <DomainPathStep
                    key={label}
                    label={label}
                    step={step}
                    media={media}
                    order={index}
                    last={index === steps.length - 1}
                />
            ))}
        </ol>
    );
}

/**
 * How often a step turned green while on screen. Derived during render
 * (React's "adjust state on prop change"), so the first paint never
 * animates and a step that was already green stays still.
 */
function useTurnedGreen(state: StatusState): number {
    const [seen, setSeen] = useState(state);
    const [turns, setTurns] = useState(0);

    if (seen !== state) {
        setSeen(state);

        if (state === 'active') {
            setTurns(turns + 1);
        }
    }

    return turns;
}

function DomainPathStep({
    label,
    step,
    media,
    order,
    last,
}: {
    label: string;
    step: Step;
    media?: ReactNode;
    order: number;
    last: boolean;
}) {
    const turns = useTurnedGreen(step.state);

    return (
        <li
            data-setting={label === 'HTTPS' ? 'domain-https' : undefined}
            className="relative grid min-w-0 grid-cols-[4.5rem_minmax(0,1fr)] items-center gap-x-3 gap-y-1 px-5 py-3 @xl/settings:flex @xl/settings:flex-col @xl/settings:items-stretch @xl/settings:gap-1.5 @xl/settings:py-4"
        >
            <span className="type-small text-muted-foreground">{label}</span>
            {/* Re-mounts when the step turns green: the new status settles
                in (status change, §8), DNS first, then HTTPS, then Traffic. */}
            <span
                key={turns}
                style={
                    turns > 0
                        ? { animationDelay: `${order * 120}ms` }
                        : undefined
                }
                className={cn(
                    'flex min-w-0 items-center gap-2 type-body font-medium',
                    turns > 0 && 'motion-safe:animate-enter',
                )}
            >
                <StatusIcon state={step.state} />
                <span className="truncate">{step.title}</span>
            </span>
            {media}
            {step.detail && (
                <span className="col-start-2 truncate type-small text-muted-foreground">
                    {step.detail}
                </span>
            )}
            {!last && (
                <ArrowRight
                    aria-hidden="true"
                    className="absolute top-1/2 -right-2 z-10 hidden size-4 -translate-y-1/2 rounded-full bg-card text-faint @xl/settings:block"
                />
            )}
        </li>
    );
}

export function edgeStep({
    edges,
    noPort = false,
    staged = false,
}: {
    edges: App.Data.Canvas.EdgeServerData[];
    /** The service has no port to send requests to. */
    noPort?: boolean;
    /** The domain isn't routed before the next deploy. */
    staged?: boolean;
}): Step {
    if (noPort && edges.length > 0) {
        return {
            state: 'warning',
            title: 'No port set',
            detail: 'Visitors get an error',
        };
    }

    if (staged && edges.length > 0) {
        return { state: 'staged', title: 'With the next deploy' };
    }

    return edges.length === 0
        ? {
              state: 'warning',
              title: 'No server serves traffic',
              detail: 'Turn on Serve traffic for one of your servers.',
          }
        : {
              state: edges.some((edge) => edge.status === 'online')
                  ? 'active'
                  : 'failed',
              title:
                  edges.length === 1
                      ? `Served by ${edges[0].name}`
                      : `Served by ${edges.length} servers`,
              detail:
                  edges.length > 1
                      ? edges.map((edge) => edge.name).join(', ')
                      : undefined,
          };
}

export type DomainSummary = {
    state: StatusState;
    live: number;
    total: number;
    /** One sentence for the Domains page: problems first, never greener than the worst. */
    sentence: string;
};

function count(n: number, one: string, many: string): string {
    return n === 1 ? one.replace('{n}', '1') : many.replace('{n}', String(n));
}

/**
 * The Domains page's one line (design-system §3.3 Summaries): "All 2
 * live" only when each is; otherwise what isn't, worst first: "1 needs a
 * look", "1 waits for DNS", "HTTPS pending for 1 domain".
 */
export function summarizeDomains(
    domains: Domain[],
    noPort = false,
): DomainSummary {
    const states = domains.map((domain) => {
        const dns = dnsStep(domain);

        return overall(
            domain,
            dns,
            certificateStep(domain, dns.state === 'active'),
            noPort && domain.redirect === null,
        );
    });
    const by = (label: string) =>
        states.filter((s) => s.label === label).length;
    const failed = states.filter((s) => s.state === 'failed').length;
    const dns = by('Waiting for DNS');
    const https = by('HTTPS pending');
    const renewal = by('Renewal overdue');
    const port = by('No port set');
    const staged = states.filter((s) => s.state === 'staged').length;
    const live = states.filter((s) => s.state === 'active').length;
    const parts = [
        failed > 0
            ? count(failed, '{n} needs attention', '{n} need attention')
            : null,
        renewal > 0
            ? count(
                  renewal,
                  'renewal overdue for {n} domain',
                  'renewal overdue for {n} domains',
              )
            : null,
        dns > 0 ? count(dns, '{n} waits for DNS', '{n} wait for DNS') : null,
        https > 0
            ? count(
                  https,
                  'HTTPS pending for {n} domain',
                  'HTTPS pending for {n} domains',
              )
            : null,
        port > 0
            ? count(
                  port,
                  '{n} has no port to send visitors to',
                  '{n} have no port to send visitors to',
              )
            : null,
        staged > 0
            ? count(
                  staged,
                  '{n} goes live with the next deploy',
                  '{n} go live with the next deploy',
              )
            : null,
    ].filter((part): part is string => part !== null);
    const sentence =
        parts.length === 0
            ? domains.length === 1
                ? 'Live with HTTPS.'
                : `All ${domains.length} live with HTTPS.`
            : `${parts.join(', ').replace(/^./, (c) => c.toUpperCase())}.`;

    return {
        state: failed > 0 ? 'failed' : parts.length > 0 ? 'warning' : 'active',
        live,
        total: domains.length,
        sentence,
    };
}
