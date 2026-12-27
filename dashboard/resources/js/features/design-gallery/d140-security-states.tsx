import { FixGroupList } from '@/features/security/action-needed';
import { FixedForYou } from '@/features/security/fixed-for-you';
import { SecurityHero } from '@/features/security/security-hero';
import {
    detail,
    Finding,
    group,
    Labelled,
    page,
    ref,
} from './w10-security-states';

/**
 * Security after D140 with sample data: the normal case ("Nothing needs
 * you" and the calm "Fixed automatically" card with lockfile notes), "Action needed"
 * for an urgent package whose automatic update failed, the card while
 * updates are still on their way, and a finding that is being fixed
 * automatically. Buttons do nothing.
 */
export const title =
    'Security: Action needed, Fixed automatically, Other findings (D140)';

type Fix = App.Data.Security.AutomaticFixData;
type Fixes = App.Data.Security.AutomaticFixesData;

const hoursAgo = (hours: number) =>
    new Date(Date.now() - hours * 3_600_000).toISOString();

function fix(
    pkg: string,
    from: string,
    to: string,
    service: ReturnType<typeof ref>,
    over: Partial<Fix> = {},
): Fix {
    return {
        id: `spt_${pkg}_${service.name}`,
        package: pkg,
        ecosystem: 'npm',
        fromVersion: from,
        toVersion: to,
        status: 'deployed',
        service,
        at: hoursAgo(30),
        deploymentHref: '#',
        lockfile: null,
        failure: null,
        vulnerabilities: 1,
        ...over,
    };
}

const web = ref('web', 'shop');
const api = { ...ref('api', 'shop'), logo: 'laravel' };
const blog = ref('site', 'blog');

const month: Fixes = {
    vulnerabilities: 7,
    services: 3,
    pending: 1,
    failed: 0,
    fixes: [
        fix('next', '15.5.2', '15.5.7', web, {
            status: 'pending',
            at: hoursAgo(0.2),
            vulnerabilities: 2,
        }),
        fix('node', '24.22.2', '24.22.3', web, {
            ecosystem: 'binary',
            at: hoursAgo(5),
            vulnerabilities: 2,
        }),
        fix('nanoid', '3.3.6', '3.3.8', web, {
            at: hoursAgo(5),
            lockfile: 'package-lock.json',
        }),
        fix('laravel/framework', '12.8.1', '12.8.3', api, {
            ecosystem: 'packagist',
            at: hoursAgo(50),
            lockfile: 'composer.lock',
        }),
        fix('frankenphp', '1.9.0', '1.9.1', api, {
            ecosystem: 'binary',
            at: hoursAgo(50),
        }),
        fix('axios', '1.7.4', '1.7.9', blog, { at: hoursAgo(300) }),
    ],
};

const failedOne: Fixes = {
    vulnerabilities: 2,
    services: 1,
    pending: 0,
    failed: 1,
    fixes: [
        fix('next', '15.5.2', '15.5.7', web, {
            status: 'failed',
            at: hoursAgo(1),
            failure: 'The build failed, so web keeps running 15.5.2.',
            vulnerabilities: 2,
        }),
        fix('nanoid', '3.3.6', '3.3.8', blog, {
            at: hoursAgo(20),
            vulnerabilities: 2,
            lockfile: 'package-lock.json',
        }),
    ],
};

const onTheirWay: Fixes = {
    vulnerabilities: 0,
    services: 0,
    pending: 2,
    failed: 0,
    fixes: [
        fix('next', '15.5.2', '15.5.7', web, {
            status: 'pending',
            at: hoursAgo(0.1),
            vulnerabilities: 2,
        }),
        fix('laravel/framework', '12.8.1', '12.8.3', api, {
            status: 'pending',
            ecosystem: 'packagist',
            at: hoursAgo(0.1),
        }),
    ],
};

const urgent = [
    group('next', [web], {
        severity: 'critical',
        cvss: 9.1,
        versions: ['15.5.2'],
        fixedVersion: '15.5.7',
        impact: 'Attackers could get past authorization.',
        advisories: [
            {
                id: 'GHSA-f82v-jwr5-mffw',
                title: 'Authorization bypass in Next.js middleware',
                severity: 'critical',
                cvss: 9.1,
                knownExploited: false,
                fixedVersion: '15.5.7',
                services: 1,
                finding: 'fnd_1',
            },
        ],
    }),
];

const automatic = detail({
    fix: {
        kind: 'automatic',
        text: 'launchroom is updating next to 15.5.7 in web. It moves to Fixed automatically once it’s live.',
        command: null,
        redeployUrl: null,
        settingsUrl: null,
    },
    headline: 'Next.js bug lets attackers skip web’s access checks (critical)',
    finding: {
        ...detail({
            fix: {
                kind: 'none',
                text: '',
                command: null,
                redeployUrl: null,
                settingsUrl: null,
            },
        }).finding,
        advisory: 'GHSA-f82v-jwr5-mffw',
        severity: 'critical',
        cvss: 9.1,
        ecosystem: 'npm',
        package: 'next',
        version: '15.5.2',
        fixedVersion: '15.5.7',
        level: 'fixing',
        reasons: [],
        service: web,
    },
    kind: 'library',
    lockfile: 'package-lock.json',
    otherServices: [],
    domains: ['shop.example.com'],
    checks: [
        {
            rule: 'A1',
            passed: true,
            label: 'In a live deployment outside previews',
        },
        {
            rule: 'A2',
            passed: true,
            label: 'Runtime dependency (package-lock.json)',
        },
        { rule: 'A3', passed: true, label: 'Critical severity (CVSS 9.1)' },
        { rule: 'A4', passed: true, label: 'Fixed in 15.5.7' },
        {
            rule: 'A5',
            passed: true,
            label: 'Can be triggered over the network',
        },
        { rule: 'A6', passed: true, label: 'Public on shop.example.com' },
        {
            rule: 'A8',
            passed: true,
            label: 'Attackers could get past authorization',
        },
        {
            rule: 'A9',
            passed: false,
            label: 'launchroom is updating it to 15.5.7 automatically',
        },
    ],
});

export default function D140SecurityStates() {
    return (
        <div className="flex flex-col gap-10">
            <Labelled label="The normal case: nothing needs attention, Fixed automatically with lockfile notes">
                <div className="flex flex-col gap-10">
                    <SecurityHero data={page([])} groups={[]} range="24h" />
                    <FixedForYou fixes={month} />
                </div>
            </Labelled>
            <Labelled label="Action needed: the automatic update of an urgent package didn’t go live">
                <div className="flex flex-col gap-10">
                    <SecurityHero
                        data={page(urgent)}
                        groups={urgent}
                        range="24h"
                    />
                    <FixGroupList
                        groups={urgent}
                        onOpen={() => undefined}
                        onInvestigate={() => undefined}
                        onChanged={() => undefined}
                        canManage
                    />
                    <FixedForYou fixes={failedOne} />
                </div>
            </Labelled>
            <Labelled label="Updates on their way, nothing live yet">
                <FixedForYou fixes={onTheirWay} />
            </Labelled>
            <Labelled label="Finding: fixing automatically">
                <Finding detail={automatic} />
            </Labelled>
        </div>
    );
}
