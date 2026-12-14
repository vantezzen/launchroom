import { useState } from 'react';
import type { ReactNode } from 'react';
import {
    AddDomainFields,
    hostnameHint,
    offersWww,
} from '@/features/domains/add-domain-dialog';
import { DnsConnectionSettings } from '@/features/domains/cloudflare-connection';
import { DnsSetup } from '@/features/domains/dns-setup';
import { DomainCard } from '@/features/domains/domain-card';
import type { RoutingDraft } from '@/features/domains/domain-routing';
import {
    RoutingFields,
    RoutingRow,
    draftOf,
    draftProblems,
} from '@/features/domains/domain-routing';
import { summarizeDomains } from '@/features/domains/domain-steps';
import { ExceptionsEditor } from '@/features/domains/protection-controls';
import { ProtectionLine } from '@/features/domains/protection-line';
import { DnsPlanPreview } from '@/features/domains/set-up-dns';

/**
 * W11 (D126-D128): domains and routing with sample data. The add dialog's
 * first step (fresh, the apex + www choice, redirect mode with an error),
 * the DNS setup while waiting (countdown, a mismatch in one sentence,
 * provider steps for Cloudflare and GoDaddy, the provider picker), cards
 * for HTTPS pending, a late renewal, a redirect domain and a domain with
 * routing, the routing editor (empty, filled, errors), the environment's
 * protection line and the paths that skip the sign-in. Nothing posts.
 */

export const title = 'Domains: setup, DNS help, redirects, routing, protection';

const now = Date.now();
const ago = (seconds: number) => new Date(now - seconds * 1000).toISOString();
const inSeconds = (seconds: number) =>
    new Date(now + seconds * 1000).toISOString();
const route: [string, string, string] = [
    'prj_gallery',
    'env_gallery',
    'svc_gallery',
];
const noop = () => undefined;

const edges: App.Data.Canvas.EdgeServerData[] = [
    {
        id: 'srv_gallery',
        name: 'fra-1',
        status: 'online',
        device: null,
        cloudflareTrust: true,
        rateLimit: true,
    },
];

const oldEdges: App.Data.Canvas.EdgeServerData[] = [
    ...edges,
    {
        id: 'srv_gallery_old',
        name: 'hel-1',
        status: 'online',
        device: null,
        cloudflareTrust: false,
        rateLimit: false,
    },
];

function check(
    patch: Partial<App.Data.Domains.DnsCheckData>,
): App.Data.Domains.DnsCheckData {
    return {
        status: 'missing',
        hostname: 'example.com',
        addresses: [],
        expected: ['168.119.52.10'],
        cname: null,
        message: '',
        checkedAt: ago(12),
        proxy: null,
        reachedOverHttp: false,
        zone: null,
        provider: null,
        nextCheckAt: inSeconds(240),
        ...patch,
    };
}

function domain(
    patch: Partial<App.Data.Canvas.DomainData>,
): App.Data.Canvas.DomainData {
    const hostname = patch.hostname ?? 'example.com';

    return {
        id: `dom_${hostname}`,
        hostname,
        kind: 'custom',
        redirectTo: null,
        certificate: null,
        dnsRecords: [{ type: 'A', name: hostname, value: '168.119.52.10' }],
        staged: false,
        canDelete: true,
        verification: null,
        wwwRedirect: false,
        cnameTarget: null,
        apex: true,
        canRedirectWww: true,
        hsts: false,
        canSetHsts: true,
        redirect: null,
        targetPort: null,
        headers: [],
        allowFrom: [],
        paths: [],
        canRoute: true,
        zone: 'example.com',
        dnsProvider: null,
        rateLimit: null,
        throughCloudflare: false,
        dnsSetup: null,
        botCheck: null,
        ...patch,
    };
}

const issued: App.Data.Domains.CertificateData = {
    status: 'issued',
    issuer: 'Let’s Encrypt',
    notBefore: ago(86400 * 80),
    expiresAt: inSeconds(86400 * 10),
    wildcard: false,
    error: null,
    errorAt: null,
    checkedAt: ago(60),
    warning: null,
    failureKind: null,
    retryAfter: null,
    problem: null,
};

const ok = check({
    status: 'ok',
    addresses: ['168.119.52.10'],
    nextCheckAt: null,
});

const options: App.Data.Domains.RoutingOptionsData = {
    ports: [3000, 9001],
    mainPort: 3000,
    services: [
        { id: 'svc_api', name: 'api' },
        { id: 'svc_docs', name: 'docs' },
    ],
    protection: { enabled: true, exceptions: ['/api/webhooks'] },
    protectionUrl: '#w11-domains',
    limits: {
        headers: 32,
        paths: 16,
        allowFrom: 64,
        exceptions: 16,
        rateLimitRules: 8,
        rateLimitExcept: 16,
        rateLimitRequests: 100000,
        botCheckExcept: 16,
    },
    rateLimitUpdate: [],
    botCheckUpdate: [],
};

const live = (seconds: number) => ({
    checking: false,
    live: true,
    nextAt: now + seconds * 1000,
    check: noop,
});

function Example({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <span className="type-label text-muted-foreground">{title}</span>
            {children}
        </div>
    );
}

function Panel({ children }: { children: ReactNode }) {
    return (
        <div className="@container/settings rounded-xl border bg-recessed px-5 py-4">
            {children}
        </div>
    );
}

function AddFields({
    initial,
    mode: initialMode = 'serve',
    redirect: initialRedirect = { url: '', status: 301, keepPath: true },
    redirectErrors = {},
}: {
    initial: string;
    mode?: 'serve' | 'redirect';
    redirect?: { url: string; status: number; keepPath: boolean };
    redirectErrors?: { url?: string };
}) {
    const [host, setHost] = useState(initial);
    const [mode, setMode] = useState(initialMode);
    const [www, setWww] = useState<'with-www' | 'only'>('with-www');
    const [redirect, setRedirect] = useState(initialRedirect);

    return (
        <div className="max-w-xl rounded-xl border bg-card p-6 shadow-card">
            <AddDomainFields
                host={host}
                onHost={setHost}
                hint={hostnameHint(host, null)}
                mode={mode}
                onMode={setMode}
                apex={mode === 'serve' && offersWww(host)}
                www={www}
                onWww={setWww}
                redirect={redirect}
                onRedirect={setRedirect}
                redirectErrors={redirectErrors}
            />
        </div>
    );
}

function Routing(props: { initial: RoutingDraft; errors?: boolean }) {
    return <RoutingWith {...props} options={options} />;
}

function RoutingWith({
    initial,
    errors,
    options,
    domain: shown = domain({ hostname: 'shop.example.com' }),
}: {
    initial: RoutingDraft;
    errors?: boolean;
    options: App.Data.Domains.RoutingOptionsData;
    domain?: App.Data.Canvas.DomainData;
}) {
    const [draft, setDraft] = useState(initial);

    return (
        <div className="max-w-2xl rounded-xl border bg-card p-6 shadow-card">
            <RoutingFields
                domain={shown}
                options={options}
                draft={draft}
                onChange={setDraft}
                errors={
                    errors ? draftProblems(draft) : draftProblems(draft, true)
                }
            />
        </div>
    );
}

function Exceptions() {
    const [value, setValue] = useState(['/api/webhooks', '/slack/events']);

    return (
        <div className="max-w-xl rounded-xl border bg-card p-5">
            <ExceptionsEditor
                idPrefix="gallery"
                value={value}
                onChange={setValue}
            />
        </div>
    );
}

const waiting = domain({
    hostname: 'example.com',
    wwwRedirect: true,
    verification: check({}),
});
const mismatch = domain({
    hostname: 'example.com',
    id: 'dom_mismatch',
    verification: check({ status: 'mismatch', addresses: ['76.76.21.21'] }),
});
const cloudflare = domain({
    hostname: 'shop.example.com',
    id: 'dom_cloudflare',
    apex: false,
    canRedirectWww: false,
    dnsProvider: 'cloudflare',
    verification: check({
        hostname: 'shop.example.com',
        provider: 'cloudflare',
    }),
});
const godaddy = domain({
    hostname: 'example.com',
    id: 'dom_godaddy',
    wwwRedirect: true,
    dnsProvider: 'godaddy',
    verification: check({ provider: 'godaddy' }),
});
const unknown = domain({
    hostname: 'www.example.co.uk',
    id: 'dom_unknown',
    apex: false,
    zone: 'example.co.uk',
    verification: check({ hostname: 'www.example.co.uk', checkedAt: ago(48) }),
});

const pending = domain({
    hostname: 'example.com',
    id: 'dom_pending',
    wwwRedirect: true,
    verification: ok,
    certificate: {
        ...issued,
        status: 'pending',
        issuer: null,
        expiresAt: null,
    },
});
const late = domain({
    hostname: 'api.example.com',
    id: 'dom_late',
    apex: false,
    canRedirectWww: false,
    verification: ok,
    certificate: {
        ...issued,
        warning: 'expiring',
        expiresAt: inSeconds(86400 * 6),
    },
});
const redirect = domain({
    hostname: 'old-shop.com',
    id: 'dom_redirect',
    zone: 'old-shop.com',
    canRedirectWww: false,
    canSetHsts: false,
    redirect: { url: 'https://example.com/shop', status: 301, keepPath: true },
    verification: ok,
    certificate: issued,
});
const routed = domain({
    hostname:
        'a-very-long-preview-name-for-the-summer-campaign.shop.example.com',
    id: 'dom_routed',
    apex: false,
    canRedirectWww: false,
    verification: ok,
    certificate: issued,
    targetPort: 9001,
    paths: [{ prefix: '/api', service: 'svc_api', strip: true }],
    headers: [{ name: 'Cache-Control', value: 'public, max-age=3600' }],
    allowFrom: ['203.0.113.0/24', '198.51.100.7/32'],
});

const limited = domain({
    hostname: 'shop.example.com',
    id: 'dom_limited',
    apex: false,
    canRedirectWww: false,
    verification: { ...ok, proxy: 'Cloudflare', reachedOverHttp: true },
    throughCloudflare: true,
    certificate: issued,
    rateLimit: {
        mode: 'block',
        rules: [
            { prefix: null, requests: 600, windowSeconds: 60 },
            { prefix: '/login', requests: 10, windowSeconds: 60 },
        ],
        except: ['/health'],
    },
});

const dnsPlan: App.Data.Dns.DnsSetupPlanData = {
    provider: 'cloudflare',
    proxied: false,
    changeCount: 4,
    fingerprint: 'f'.repeat(64),
    hosts: [
        {
            hostname: 'example.com',
            domainId: 'dom_example',
            zone: 'example.com',
            changes: [
                {
                    change: 'replace',
                    type: 'A',
                    name: 'example.com',
                    from: '203.0.113.9',
                    to: '168.119.52.10',
                    proxied: false,
                    recordId: null,
                },
                {
                    change: 'add',
                    type: 'AAAA',
                    name: 'example.com',
                    from: null,
                    to: '2a01:4f8:c17:1::1',
                    proxied: false,
                    recordId: null,
                },
            ],
            untouched: [
                'MX mx1.mail.example.net',
                'TXT v=spf1 include:mail.example.net -all',
            ],
            refusal: null,
            note: null,
            zoneId: null,
        },
        {
            hostname: 'www.example.com',
            domainId: 'dom_www',
            zone: 'example.com',
            changes: [
                {
                    change: 'remove',
                    type: 'A',
                    name: 'www.example.com',
                    from: '203.0.113.9',
                    to: null,
                    proxied: false,
                    recordId: null,
                },
                {
                    change: 'add',
                    type: 'CNAME',
                    name: 'www.example.com',
                    from: null,
                    to: 'web-production.shop.apps.example.com',
                    proxied: false,
                    recordId: null,
                },
            ],
            untouched: [],
            refusal: null,
            note: null,
            zoneId: null,
        },
        {
            hostname: 'shop.other.org',
            domainId: 'dom_other',
            zone: null,
            changes: [],
            untouched: [],
            refusal:
                'The token can’t change DNS for shop.other.org. Add its zone to the token in Cloudflare, then verify it again in Settings → DNS.',
            note: null,
            zoneId: null,
        },
    ],
};

const dnsSettings = (connected: boolean): App.Data.Dns.DnsSettingsPageData => ({
    cloudflare: connected
        ? {
              id: 'dnc_gallery',
              provider: 'cloudflare',
              zones: ['example.com', 'shop.dev'],
              verifiedAt: ago(180),
              lastError: null,
              createdAt: ago(86400),
          }
        : null,
    canManage: true,
    tokenUrl: 'https://dash.cloudflare.com/profile/api-tokens',
    certificateTokenAvailable: !connected,
});

export default function W11DomainsStates() {
    const summary = summarizeDomains([pending, late, redirect, waiting]);

    return (
        <div className="flex flex-col gap-10">
            <Example title="Add a domain: fresh">
                <AddFields initial="" />
            </Example>
            <Example title="Add a domain: the domain itself offers www (recommended)">
                <AddFields initial="example.com" />
            </Example>
            <Example title="Add a domain: redirect to another URL, with an error">
                <AddFields
                    initial="old-shop.com"
                    mode="redirect"
                    redirect={{
                        url: 'https://Example.com/{path}',
                        status: 308,
                        keepPath: false,
                    }}
                    redirectErrors={{
                        url: 'Enter a full address such as https://new-site.com/blog, in lowercase, without spaces or { }.',
                    }}
                />
            </Example>

            <Example title="Waiting for DNS: countdown, apex + www records, provider picker">
                <Panel>
                    <DnsSetup
                        domain={waiting}
                        check={live(12)}
                        canCheck
                        heading="Point example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Points somewhere else, in one sentence">
                <Panel>
                    <DnsSetup
                        domain={mismatch}
                        check={{ ...live(4), live: false, nextAt: null }}
                        canCheck
                        heading="Point example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Provider found: Cloudflare (subdomain)">
                <Panel>
                    <DnsSetup
                        domain={cloudflare}
                        check={live(18)}
                        canCheck
                        heading="Point shop.example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Set up DNS: Cloudflare connected">
                <Panel>
                    <DnsSetup
                        domain={{ ...cloudflare, dnsSetup: 'ready' }}
                        check={live(18)}
                        canCheck
                        heading="Point shop.example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Set up DNS: zone at Cloudflare, not connected">
                <Panel>
                    <DnsSetup
                        domain={{ ...cloudflare, dnsSetup: 'connect' }}
                        check={live(18)}
                        canCheck
                        heading="Point shop.example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Set up DNS: the changes before applying">
                <Panel>
                    <DnsPlanPreview plan={dnsPlan} />
                </Panel>
            </Example>
            <Example title="Settings, DNS: connect Cloudflare">
                <DnsConnectionSettings page={dnsSettings(false)} />
            </Example>
            <Example title="Settings, DNS: connected">
                <DnsConnectionSettings page={dnsSettings(true)} />
            </Example>
            <Example title="Provider found: GoDaddy (domain itself + www)">
                <Panel>
                    <DnsSetup
                        domain={godaddy}
                        check={live(7)}
                        canCheck
                        heading="Point example.com here"
                    />
                </Panel>
            </Example>
            <Example title="Provider unknown, second-level zone (co.uk)">
                <Panel>
                    <DnsSetup
                        domain={unknown}
                        check={{
                            checking: true,
                            live: true,
                            nextAt: null,
                            check: noop,
                        }}
                        canCheck
                        heading="Point www.example.co.uk here"
                    />
                </Panel>
            </Example>

            <Example title={`Domains summary: “${summary.sentence}”`}>
                <div className="@container/settings flex max-w-3xl flex-col gap-4">
                    <ProtectionLine
                        protection={options.protection!}
                        href="#w11-domains"
                    />
                    <ul className="flex flex-col gap-4">
                        <DomainCard
                            domain={pending}
                            route={route}
                            edges={edges}
                            canUpdate={false}
                        />
                        <DomainCard
                            domain={late}
                            route={route}
                            edges={edges}
                            canUpdate
                        />
                        <DomainCard
                            domain={redirect}
                            route={route}
                            edges={edges}
                            canUpdate
                        >
                            <RoutingRow
                                domain={redirect}
                                options={options}
                                canUpdate
                                onEdit={noop}
                            />
                        </DomainCard>
                        <DomainCard
                            domain={routed}
                            route={route}
                            edges={edges}
                            canUpdate
                        >
                            <RoutingRow
                                domain={routed}
                                options={options}
                                canUpdate
                                onEdit={noop}
                            />
                        </DomainCard>
                    </ul>
                </div>
            </Example>

            <Example title="Through Cloudflare, with a rate limit">
                <div className="@container/settings rounded-xl border bg-recessed p-4">
                    <ul className="flex flex-col gap-4">
                        <DomainCard
                            domain={limited}
                            route={route}
                            edges={edges}
                            canUpdate
                        >
                            <RoutingRow
                                domain={limited}
                                options={options}
                                canUpdate
                                onEdit={noop}
                            />
                        </DomainCard>
                        <DomainCard
                            domain={{
                                ...limited,
                                id: 'dom_limited_old',
                                hostname: 'api.example.com',
                            }}
                            route={route}
                            edges={oldEdges}
                            canUpdate
                        />
                    </ul>
                </div>
            </Example>
            <Example title="Routing: rate limit, block with a custom rule">
                <Routing
                    initial={{
                        ...draftOf(limited),
                        rateLimit: {
                            mode: 'block',
                            rules: [
                                {
                                    prefix: '',
                                    requests: 600,
                                    windowSeconds: 60,
                                },
                                {
                                    prefix: '/login',
                                    requests: 10,
                                    windowSeconds: 60,
                                },
                                {
                                    prefix: '/api',
                                    requests: 50,
                                    windowSeconds: 10,
                                    custom: true,
                                },
                            ],
                            except: ['/health'],
                        },
                    }}
                />
            </Example>
            <Example title="Routing: rate limit in log only, one server not updated">
                <RoutingWith
                    options={{ ...options, rateLimitUpdate: ['hel-1'] }}
                    initial={{
                        ...draftOf(domain({})),
                        rateLimit: {
                            mode: 'log',
                            rules: [
                                {
                                    prefix: '/api',
                                    requests: 300,
                                    windowSeconds: 60,
                                },
                            ],
                            except: [],
                        },
                    }}
                />
            </Example>
            <Example title="Routing: bot protection on, with excluded paths">
                <RoutingWith
                    options={{ ...options, protection: null }}
                    initial={{
                        ...draftOf(domain({})),
                        botCheck: {
                            mode: 'on',
                            except: ['/webhooks', '/embed'],
                        },
                    }}
                />
            </Example>
            <Example title="Routing: bot protection in log only, through Cloudflare, one server not updated">
                <RoutingWith
                    options={{
                        ...options,
                        protection: null,
                        botCheckUpdate: ['hel-1'],
                    }}
                    domain={limited}
                    initial={{
                        ...draftOf(limited),
                        botCheck: { mode: 'log', except: [] },
                    }}
                />
            </Example>
            <Example title="Routing: empty">
                <Routing initial={draftOf(domain({}))} />
            </Example>
            <Example title="Routing: filled">
                <Routing initial={draftOf(routed)} />
            </Example>
            <Example title="Routing: errors from the checks">
                <Routing
                    errors
                    initial={{
                        targetPort: null,
                        redirect: null,
                        paths: [
                            {
                                prefix: '/api/',
                                service: 'svc_api',
                                strip: false,
                            },
                            { prefix: '/docs', service: '', strip: false },
                        ],
                        headers: [
                            { name: 'Set-Cookie', value: 'a=b' },
                            { name: 'X-Frame-Options', value: '{env.SECRET}' },
                        ],
                        allowFrom: ['10.0.0.0/7', '203.0.113.7/24'],
                        rateLimit: {
                            mode: 'block',
                            rules: [
                                {
                                    prefix: '/login/',
                                    requests: 0,
                                    windowSeconds: 60,
                                    custom: true,
                                },
                            ],
                            except: ['health'],
                        },
                        botCheck: {
                            mode: 'on',
                            except: ['/webhooks', 'webhooks'],
                        },
                    }}
                />
            </Example>

            <Example title="Protected environment: paths that skip the sign-in">
                <Exceptions />
            </Example>
        </div>
    );
}
