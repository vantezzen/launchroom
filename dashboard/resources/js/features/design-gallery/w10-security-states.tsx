import { useState } from 'react';
import type { ReactNode } from 'react';
import { FirewallSection } from '@/features/security/firewall-section';
import { AlsoIn, FindingDetailBody } from '@/features/security/finding-detail';
import { card } from '@/features/security/format';
import { SecurityHero } from '@/features/security/security-hero';

/**
 * The Security page and a finding (U43, D125) with sample data: the hero
 * with "Your apps" and without anything to fix, the finding page's How to
 * fix for each kind of fix (Redeploy, a lockfile update with its command,
 * no fix yet, fixed), "Increases risk / Reduces risk", "Also in" collapsed and
 * open, and the firewall's watch mode copy. Buttons do nothing.
 */
export const title = 'Security page and finding (W10)';

type PageData = App.Data.Security.SecurityPageData;
type Detail = App.Data.Security.FindingDetailData;
type ServiceRef = App.Data.Security.SecurityServiceRefData;
type FixGroup = App.Data.Security.FixGroupData;

const at = '2026-11-20T08:12:00Z';
const now = new Date().toISOString();

export function ref(
    name: string,
    project: string,
    environment = 'production',
): ServiceRef {
    return {
        id: `svc_${name}_${project}`,
        name,
        logo:
            name === 'clickhouse'
                ? 'clickhouse'
                : name === 'web'
                  ? 'nextjs'
                  : 'node',
        kind: name === 'clickhouse' ? 'image' : 'app',
        projectId: `prj_${project}`,
        projectName: project,
        environmentId: `env_${project}_${environment}`,
        environmentName: environment,
        href: '#',
    };
}

export function group(
    pkg: string,
    services: ServiceRef[],
    over: Partial<FixGroup> = {},
): FixGroup {
    return {
        key: `fix_${pkg}`,
        ecosystem: 'npm',
        package: pkg,
        versions: ['4.17.20'],
        fixedVersion: '4.17.21',
        severity: 'high',
        cvss: 7.5,
        knownExploited: false,
        knownExploitedSince: null,
        impact: null,
        headline: null,
        production: true,
        services: services.map((service) => ({
            service,
            production: true,
            version: '4.17.20',
            fixedVersion: '4.17.21',
            severity: 'high',
            knownExploited: false,
            findings: [`fnd_${service.id}`],
            lead: `fnd_${service.id}`,
            investigation: null,
        })),
        advisories: [],
        lead: `fnd_${pkg}`,
        ...over,
    };
}

const feeds: App.Data.Security.FeedStateData[] = [
    ['osv', 'OSV', 'osv.dev'],
    ['kev', 'CISA KEV', 'cisa.gov'],
    ['eol', 'endoflife.date', 'endoflife.date'],
].map(([feed, label, host]) => ({
    feed,
    label,
    host,
    enabled: true,
    lastSuccessAt: at,
    failingSince: null,
    lastError: null,
    items: 1,
}));

function firewall(
    over: Partial<App.Data.Security.WafOverviewData> = {},
): App.Data.Security.WafOverviewData {
    return {
        range: '24h',
        bucketSeconds: 3600,
        timestamps: [],
        series: [],
        blocked: 0,
        detected: 0,
        categories: [],
        services: [],
        watching: [],
        recent: [],
        edges: [],
        ruleSet: 'OWASP CRS 4.25.0',
        networksVisible: true,
        deploys: [],
        ...over,
    };
}

export function page(
    fixGroups: FixGroup[],
    over: Partial<PageData> = {},
): PageData {
    return {
        hasServices: true,
        checkedAt: now,
        checksOff: false,
        feeds,
        canCheckNow: true,
        nextCheckAt: null,
        canManageSources: true,
        canManage: true,
        summary: {
            actionNeeded: fixGroups.length,
            actionNeededServices: 4,
            packages: 3214,
            servicesChecked: 14,
            pendingInventories: 0,
            blocked: 312,
            previousBlocked: 280,
            blockedSeries: [4, 9, 12, 8, 20, 14, 11, 16, 9, 22, 13, 18],
            protectedServices: 9,
            watchingServices: 1,
            routedServices: 10,
            requests: 81_000,
            rateLimited: 1_240,
            rateDetected: 0,
            botCheck: {
                challenged: 1_204,
                passed: 1_150,
                failed: 12,
                crawler: 310,
                detected: 0,
                domains: 2,
            },
        },
        fixGroups,
        firewall: firewall(),
        worthKnowing: [],
        runtimes: [],
        baseImages: [],
        notices: [],
        dismissed: 0,
        scope: null,
        dismissedFindings: [],
        fixedFindings: [],
        automaticFixes: null,
        ...over,
    };
}

const exploitedGroups = [
    group('next', [ref('web', 'shop'), ref('web', 'blog')], {
        knownExploited: true,
        knownExploitedSince: '2026-10-03',
        severity: 'critical',
    }),
    group('lodash', [ref('api', 'shop')]),
    group('express', [ref('api', 'shop'), ref('worker', 'billing')]),
];

const others = [
    ...['api', 'web', 'worker', 'cron'].map((n) => ref(n, 'shop')),
    ...['site', 'jobs'].map((n) => ref(n, 'blog')),
    ref('web', 'shop', 'staging'),
];

export function detail(over: Partial<Detail> & { fix: Detail['fix'] }): Detail {
    return {
        finding: {
            id: 'fnd_1',
            href: '#',
            advisory: 'CVE-2025-9230',
            title: 'Issue summary: An application using the OpenSSL HTTP client API functions may trigger an out-of-bounds read.',
            severity: 'medium',
            cvss: 5.3,
            knownExploited: false,
            knownExploitedSince: null,
            public: true,
            ecosystem: 'deb',
            package: 'libssl3',
            version: '3.0.15-1',
            fixedVersion: '3.0.17-1',
            level: 'worth_knowing',
            reasons: ['tls_at_edge'],
            status: 'open',
            firstSeenAt: at,
            service: ref('clickhouse', 'analytics'),
            investigation: null,
        },
        headline: 'OpenSSL bug can crash clickhouse (medium)',
        kind: 'os',
        scope: 'runtime',
        presence: 'installed',
        direct: false,
        lockfile: null,
        otherServices: others,
        domains: ['stats.example.com'],
        checks: [
            {
                rule: 'A1',
                passed: true,
                label: 'In a live deployment outside previews',
            },
            {
                rule: 'A2',
                passed: false,
                label: 'HTTPS ends before requests reach the app',
            },
            { rule: 'A3', passed: false, label: 'Medium severity (CVSS 5.3)' },
            { rule: 'A4', passed: true, label: 'Fixed in 3.0.17-1' },
            {
                rule: 'A5',
                passed: true,
                label: 'Can be triggered over the network',
            },
            { rule: 'A6', passed: true, label: 'Public on stats.example.com' },
        ],
        dismissedReason: null,
        dismissedNote: null,
        dismissedBy: null,
        dismissedAt: null,
        advisory: {
            ids: ['CVE-2025-9230'],
            summary: 'Out-of-bounds read in the OpenSSL HTTP client',
            details:
                'An application using the OpenSSL HTTP client API functions may trigger an out-of-bounds read if the server sends a malformed response.',
            published: '2025-09-30T00:00:00Z',
            modified: null,
            cvssV3: 'CVSS:3.1/AV:N/AC:H/PR:N/UI:N/S:U/C:N/I:N/A:H',
            cvssV4: null,
            cwe: ['CWE-125', 'CWE-400'],
            references: [],
            source: 'From Debian Security Tracker via osv.dev (CC-BY 4.0).',
        },
        investigation: null,
        wafMode: 'block',
        canDismiss: true,
        canInvestigate: true,
        canChangeFirewall: true,
        firewallUrl: '#',
        deployment: { id: 'dpl_01M5C60', sha: null, href: '#', at },
        lastSeenAt: now,
        resolvedAt: null,
        ...over,
    };
}

const redeploy = detail({
    fix: {
        kind: 'redeploy',
        text: 'Redeploy clickhouse to pull its image again. Once the image’s maintainers ship libssl3 3.0.17-1, that brings the fix.',
        command: null,
        redeployUrl: '#',
        settingsUrl: null,
    },
});

const dependency = detail({
    headline: 'lodash bug lets attackers run code in api (critical)',
    finding: {
        ...redeploy.finding,
        advisory: 'GHSA-35jh-r3h4-6jhm',
        severity: 'critical',
        cvss: 9.8,
        knownExploited: true,
        knownExploitedSince: '2026-10-03',
        ecosystem: 'npm',
        package: 'lodash',
        version: '4.17.20',
        fixedVersion: '4.17.21',
        level: 'action_needed',
        service: ref('api', 'shop'),
    },
    kind: 'library',
    direct: true,
    lockfile: 'pnpm-lock.yaml',
    otherServices: others.slice(0, 2),
    domains: ['api.example.com'],
    checks: [
        {
            rule: 'A1',
            passed: true,
            label: 'In a live deployment outside previews',
        },
        {
            rule: 'A2',
            passed: true,
            label: 'Runtime dependency (pnpm-lock.yaml)',
        },
        { rule: 'A3', passed: true, label: 'Critical severity (CVSS 9.8)' },
        { rule: 'A4', passed: true, label: 'Fixed in 4.17.21' },
        {
            rule: 'A5',
            passed: true,
            label: 'Can be triggered over the network',
        },
        { rule: 'A6', passed: true, label: 'Public on api.example.com' },
    ],
    deployment: { id: 'dpl_01M5C61', sha: '3b7d5e1', href: '#', at },
    fix: {
        kind: 'update_dependency',
        text: 'Update lodash to 4.17.21 or newer in pnpm-lock.yaml, then push the change and deploy it.',
        command: 'pnpm add lodash@4.17.21',
        redeployUrl: null,
        settingsUrl: null,
    },
});

const noFix = detail({
    headline: 'Next.js bug lets attackers skip web’s access checks (high)',
    finding: {
        ...dependency.finding,
        package: 'next',
        version: 'UNKNOWN',
        fixedVersion: null,
        severity: 'high',
        cvss: 8.1,
        service: ref('web', 'shop'),
    },
    otherServices: [],
    wafMode: 'log',
    fix: {
        kind: 'none',
        text: 'No fixed version of next yet. launchroom checks every day and shows the update here once there is one.',
        command: null,
        redeployUrl: null,
        settingsUrl: null,
    },
});

const fixed = detail({
    finding: { ...redeploy.finding, status: 'resolved' },
    otherServices: [],
    resolvedAt: now,
    fix: {
        kind: 'fixed',
        text: 'Fixed: clickhouse no longer runs this version of libssl3.',
        command: null,
        redeployUrl: null,
        settingsUrl: null,
    },
});

export function Labelled({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-label text-muted-foreground">{label}</p>
            {children}
        </div>
    );
}

export function Finding({ detail }: { detail: Detail }) {
    return (
        <div className="flex max-w-3xl flex-col gap-3">
            <p className="type-title text-[22px] leading-7">
                {detail.headline}
            </p>
            <div className="flex flex-col divide-y overflow-hidden rounded-xl border bg-card shadow-card">
                <FindingDetailBody
                    detail={detail}
                    onChanged={() => undefined}
                />
            </div>
        </div>
    );
}

export default function W10SecurityStates() {
    const [, refresh] = useState(0);
    const onChanged = () => refresh((n) => n + 1);

    return (
        <div className="flex flex-col gap-10">
            <Labelled label="Hero: things to fix, one known exploited, per project first">
                <SecurityHero
                    data={page(exploitedGroups)}
                    groups={exploitedGroups}
                    range="24h"
                />
            </Labelled>
            <Labelled label="Hero: nothing needs attention">
                <SecurityHero data={page([])} groups={[]} range="24h" />
            </Labelled>
            <Labelled label="Finding: an image service, How to fix with Redeploy">
                <Finding detail={redeploy} />
            </Labelled>
            <Labelled label="Finding: known exploited library, the lockfile command">
                <Finding detail={dependency} />
            </Labelled>
            <Labelled label="Finding: no fixed version yet, block attacks meanwhile">
                <Finding detail={noFix} />
            </Labelled>
            <Labelled label="Finding: fixed">
                <Finding detail={fixed} />
            </Labelled>
            <Labelled label="Also in, open">
                <div className={`${card} max-w-3xl p-5`}>
                    <AlsoIn services={others} defaultOpen />
                </div>
            </Labelled>
            <Labelled label="Web firewall: watch mode and recent blocks in the range">
                <FirewallSection
                    firewall={firewall({
                        watching: [
                            {
                                service: ref('api', 'shop'),
                                blocked: 0,
                                detected: 0,
                                categories: [],
                                topPath: null,
                                settingsUrl: '#',
                            },
                            {
                                service: ref('web', 'blog'),
                                blocked: 0,
                                detected: 37,
                                categories: ['SQL injection', 'Scanners'],
                                topPath: '/wp-login.php',
                                settingsUrl: '#',
                            },
                        ],
                        recent: [
                            {
                                id: 'evt_1',
                                at,
                                action: 'blocked',
                                method: 'GET',
                                path: '/api/products/:id',
                                rules: [
                                    {
                                        id: 942100,
                                        message: 'SQL injection detected',
                                        category: 'sqli',
                                    },
                                ],
                                categories: ['sqli'],
                                targets: ['ARGS:id'],
                                clientNetwork: '203.0.113.0/24',
                                score: 5,
                                reference: 'kJ3x9QpL2mN8vR4t',
                                service: ref('api', 'shop'),
                                exclusion: null,
                            },
                        ],
                        services: [
                            {
                                service: ref('api', 'shop'),
                                blocked: 1,
                                detected: 0,
                                categories: [],
                                topPath: null,
                                settingsUrl: null,
                            },
                        ],
                    })}
                    summary={page([]).summary}
                    canManage
                    onChanged={onChanged}
                />
            </Labelled>
        </div>
    );
}
