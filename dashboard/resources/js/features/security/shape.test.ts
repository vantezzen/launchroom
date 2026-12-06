import { describe, expect, test } from 'vite-plus/test';
import { versionText } from './format';
import {
    byProject,
    fixTitle,
    fixVerdict,
    fixedForYouSummary,
    lockfileNotes,
    projectsNeedingFixes,
    riskFactors,
    splitByProduction,
    verdictOf,
    worstVerdict,
} from './shape';

type FixGroup = App.Data.Security.FixGroupData;
type FixService = App.Data.Security.FixGroupServiceData;
type Investigation = App.Data.Security.FindingInvestigationData;

const done = (summary: string[]): Investigation => ({
    id: 'ivg_1',
    status: 'completed',
    startedAt: '2026-10-25T10:00:00Z',
    finishedAt: '2026-10-25T10:01:00Z',
    summary,
});

const service = (over: Partial<FixService> = {}): FixService => ({
    service: {
        id: 'svc_1',
        name: 'web',
        logo: null,
        kind: 'web',
        projectId: 'prj_1',
        projectName: 'shop',
        environmentId: 'env_1',
        environmentName: 'production',
        href: '/p/prj_1/env_1/s/svc_1',
    },
    production: true,
    version: '4.17.20',
    fixedVersion: '4.17.21',
    severity: 'high',
    knownExploited: false,
    findings: ['fnd_1'],
    lead: 'fnd_1',
    investigation: null,
    ...over,
});

const group = (over: Partial<FixGroup> = {}): FixGroup => ({
    key: 'fix_0123456789abcdef',
    ecosystem: 'npm',
    package: 'lodash',
    versions: ['4.17.20'],
    fixedVersion: '4.17.21',
    severity: 'high',
    cvss: 7.2,
    knownExploited: false,
    knownExploitedSince: null,
    impact: 'Attackers could run code on the server.',
    headline: 'Command injection in lodash',
    production: true,
    services: [service()],
    advisories: [],
    lead: 'fnd_1',
    ...over,
});

describe('fixTitle', () => {
    test('says the update, or that there is none yet', () => {
        expect(fixTitle(group())).toBe('Update lodash to 4.17.21');
        expect(fixTitle(group({ fixedVersion: null }))).toBe(
            'No fixed version of lodash yet',
        );
    });
});

describe('splitByProduction', () => {
    test('keeps the server order inside each part', () => {
        const groups = [
            group({ key: 'a' }),
            group({ key: 'b', production: false }),
            group({ key: 'c' }),
        ];
        const { production, other } = splitByProduction(groups);

        expect(production.map((g) => g.key)).toEqual(['a', 'c']);
        expect(other.map((g) => g.key)).toEqual(['b']);
    });
});

describe('worstVerdict', () => {
    test('names the service with concerning findings first', () => {
        const verdict = worstVerdict([
            service({
                investigation: done([
                    'Checked the container: 1 thing worth a look.',
                ]),
            }),
            service({
                service: { ...service().service, name: 'api' },
                investigation: done([
                    'Checked the container: 2 concerning findings.',
                ]),
            }),
        ]);

        expect(verdict).toEqual({
            state: 'failed',
            text: '2 concerning findings in api',
            more: 0,
        });
    });

    test('stays quiet when checks were clean, failed to run or never ran', () => {
        expect(
            worstVerdict([
                service(),
                service({
                    investigation: done(['The container couldn’t be checked.']),
                }),
                service({
                    investigation: done([
                        'Checked the container: nothing unusual.',
                    ]),
                }),
            ]),
        ).toBeNull();
    });
});

describe('verdictOf', () => {
    test('no investigation and a running one', () => {
        expect(verdictOf(null).title).toBe('Not investigated yet');
        expect(
            verdictOf({ ...done([]), status: 'running', finishedAt: null })
                .state,
        ).toBe('progress');
    });

    test('reads the container sentence and keeps the rest as detail', () => {
        const verdict = verdictOf(
            done([
                'Checked the container: 2 concerning findings.',
                '37 requests matched attack rules in the last 7 days.',
            ]),
        );

        expect(verdict).toMatchObject({
            state: 'failed',
            title: '2 concerning findings in the container',
            detail: '37 requests matched attack rules in the last 7 days.',
            at: '2026-10-25T10:01:00Z',
        });
        expect(
            verdictOf(done(['Checked the container: 1 concerning finding.']))
                .title,
        ).toBe('1 concerning finding in the container');
    });

    test('calm, notable and unchecked containers', () => {
        expect(
            verdictOf(done(['Checked the container: nothing unusual.'])),
        ).toMatchObject({ state: 'active', title: 'Nothing unusual found' });
        expect(
            verdictOf(done(['Checked the container: 1 thing worth a look.'])),
        ).toMatchObject({ state: 'warning', title: '1 thing worth a look' });
        expect(
            verdictOf(done(['The container couldn’t be checked.'])).state,
        ).toBe('warning');
    });
});

const inProject = (id: string, name: string, svc = 'web'): FixService =>
    service({
        service: {
            ...service().service,
            id: `svc_${svc}`,
            projectId: id,
            projectName: name,
        },
    });

describe('fixVerdict', () => {
    test('counts security updates, or things to fix when one has no fix yet', () => {
        expect(fixVerdict([])).toBe('Nothing needs you');
        expect(fixVerdict([group()])).toBe('1 security update');
        expect(fixVerdict([group(), group({ key: 'b' })])).toBe(
            '2 security updates',
        );
        expect(fixVerdict([group(), group({ fixedVersion: null })])).toBe(
            '2 things to fix',
        );
    });
});

describe('projectsNeedingFixes', () => {
    test('counts each package once per project, most first', () => {
        const groups = [
            group({
                key: 'a',
                services: [
                    inProject('prj_b', 'blog'),
                    inProject('prj_s', 'shop'),
                    inProject('prj_s', 'shop', 'api'),
                ],
            }),
            group({ key: 'b', services: [inProject('prj_s', 'shop')] }),
        ];

        expect(projectsNeedingFixes(groups)).toEqual([
            { id: 'prj_s', name: 'shop', count: 2 },
            { id: 'prj_b', name: 'blog', count: 1 },
        ]);
    });
});

describe('riskFactors', () => {
    test('splits rules that hold from ones that do not, without the fix rule', () => {
        const { riskier, safer } = riskFactors([
            { rule: 'A1', passed: true, label: 'In a live deployment' },
            { rule: 'A4', passed: true, label: 'Fixed in 4.17.21' },
            { rule: 'A6', passed: false, label: 'No public domain' },
        ]);

        expect(riskier.map((c) => c.rule)).toEqual(['A1']);
        expect(safer.map((c) => c.rule)).toEqual(['A6']);
    });
});

describe('byProject', () => {
    test('groups services by project in first seen order', () => {
        const refs = [
            inProject('prj_s', 'shop').service,
            inProject('prj_b', 'blog').service,
            inProject('prj_s', 'shop', 'api').service,
        ];

        expect(
            byProject(refs).map((g) => [g.project, g.services.length]),
        ).toEqual([
            ['shop', 2],
            ['blog', 1],
        ]);
    });
});

describe('versionText', () => {
    test('turns scanner placeholders into words', () => {
        expect(versionText('UNKNOWN')).toBe('version unknown');
        expect(versionText('(devel)')).toBe('version unknown');
        expect(versionText('')).toBe('version unknown');
        expect(versionText('3.0.15')).toBe('3.0.15');
    });
});

type AutomaticFix = App.Data.Security.AutomaticFixData;

const fix = (over: Partial<AutomaticFix> = {}): AutomaticFix => ({
    id: 'spt_1',
    package: 'nanoid',
    ecosystem: 'npm',
    fromVersion: '3.3.6',
    toVersion: '3.3.8',
    status: 'deployed',
    service: {
        id: 'svc_1',
        name: 'web',
        logo: null,
        kind: 'app',
        projectId: 'prj_1',
        projectName: 'Shop',
        environmentId: 'env_1',
        environmentName: 'production',
        href: '/x',
    },
    at: '2026-12-01T10:00:00Z',
    deploymentHref: '/d',
    lockfile: null,
    failure: null,
    vulnerabilities: 1,
    ...over,
});

describe('fixedForYouSummary', () => {
    test('counts what went live and adds what is on its way', () => {
        expect(
            fixedForYouSummary({
                vulnerabilities: 7,
                services: 3,
                pending: 2,
                failed: 1,
                fixes: [
                    fix(),
                    fix({ status: 'pending' }),
                    fix({ status: 'failed' }),
                ],
            }),
        ).toEqual({
            headline: '7 vulnerabilities in 3 services',
            meta: [
                { text: 'In the last 30 days' },
                { text: '2 more updates on the way' },
                { text: '1 didn’t go live', warning: true },
            ],
        });
    });

    test('says what is on its way when nothing went live yet', () => {
        expect(
            fixedForYouSummary({
                vulnerabilities: 0,
                services: 0,
                pending: 1,
                failed: 0,
                fixes: [fix({ status: 'pending' })],
            }).headline,
        ).toBe('1 security update on the way');
    });
});

describe('lockfileNotes', () => {
    test('one line per lockfile that still asks for the old version', () => {
        const notes = lockfileNotes([
            fix({ lockfile: 'package-lock.json' }),
            fix({ id: 'spt_2', lockfile: 'package-lock.json' }),
            fix({
                id: 'spt_3',
                status: 'pending',
                lockfile: 'package-lock.json',
            }),
            fix({ id: 'spt_4', package: 'next', lockfile: null }),
        ]);

        expect(notes.map((n) => [n.lockfile, n.text])).toEqual([
            [
                'package-lock.json',
                'in web still asks for nanoid 3.3.6. Update it next time you work on Shop.',
            ],
        ]);
    });
});
