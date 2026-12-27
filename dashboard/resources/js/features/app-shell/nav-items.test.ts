import { describe, expect, it } from 'vite-plus/test';
import { badge, navGroup, phoneNav, teamNavItems } from './nav-items';

type Signals = Parameters<typeof teamNavItems>[0];

const signals = (overrides: Partial<Signals> = {}): Signals => ({
    onboardingProgress: null,
    updateAvailable: false,
    teams: { canSearchLogs: true } as Signals['teams'],
    securityActionNeeded: 0,
    openAlertCount: 0,
    docsUrl: 'https://launchroom.vantezzen.io/docs',
    ...overrides,
});

const titles = (items: { title: string }[]) => items.map((item) => item.title);

describe('teamNavItems (D114)', () => {
    it('puts the daily pages in the main group and the rest at the bottom', () => {
        const items = teamNavItems(signals());

        expect(titles(navGroup(items, 'start'))).toEqual([]);
        expect(titles(navGroup(items, 'main'))).toEqual([
            'Projects',
            'Servers',
            'Storage',
            'Logs',
            'Analytics',
            'Security',
        ]);
        expect(titles(navGroup(items, 'bottom'))).toEqual([
            'Activity',
            'MCP',
            'Docs',
            'Settings',
        ]);
        // Backups is a Settings page now.
        expect(titles(items)).not.toContain('Backups');
    });

    it('shows Get started until onboarding is done, and Logs only to those who may search', () => {
        const items = teamNavItems(
            signals({
                teams: { canSearchLogs: false } as Signals['teams'],
                onboardingProgress: {
                    done: 2,
                    total: 5,
                    complete: false,
                    settled: false,
                    dismissed: false,
                } as Signals['onboardingProgress'],
            }),
        );

        expect(navGroup(items, 'start')).toMatchObject([
            { title: 'Get started', meta: '2/5' },
        ]);
        expect(titles(items)).not.toContain('Logs');
    });

    it('keeps the counts and the update dot', () => {
        const items = teamNavItems(
            signals({
                openAlertCount: 120,
                securityActionNeeded: 6,
                updateAvailable: true,
            }),
        );
        const byTitle = Object.fromEntries(
            items.map((item) => [item.title, item]),
        );

        expect(byTitle.Activity.meta).toBe('99+');
        expect(byTitle.Security.meta).toBe('6');
        expect(byTitle.Settings.dot).toBe('Update ready');
        expect(byTitle.Docs).toMatchObject({
            external: true,
            href: 'https://launchroom.vantezzen.io/docs',
        });
    });
});

describe('phoneNav', () => {
    it('puts three daily pages in the bar and everything else in More', () => {
        const { bar, more } = phoneNav(teamNavItems(signals()));

        expect(titles(bar)).toEqual(['Projects', 'Servers', 'Logs']);
        expect(titles(more)).toEqual([
            'Storage',
            'Analytics',
            'Security',
            'Activity',
            'MCP',
            'Docs',
            'Settings',
        ]);
    });

    it('fills the bar with Analytics when Logs is not there', () => {
        const { bar, more } = phoneNav(
            teamNavItems(
                signals({
                    teams: { canSearchLogs: false } as Signals['teams'],
                }),
            ),
        );

        expect(titles(bar)).toEqual(['Projects', 'Servers', 'Analytics']);
        expect(titles(more)).toEqual([
            'Storage',
            'Security',
            'Activity',
            'MCP',
            'Docs',
            'Settings',
        ]);
    });
});

describe('badge', () => {
    it('stays readable', () => {
        expect(badge(0)).toBeUndefined();
        expect(badge(7)).toBe('7');
        expect(badge(100)).toBe('99+');
    });
});

describe('phoneNav counts (U41)', () => {
    it('shows the open alerts on More, not the other counts', () => {
        expect(phoneNav(teamNavItems(signals())).moreCount).toBeUndefined();
        expect(
            phoneNav(teamNavItems(signals({ securityActionNeeded: 4 })))
                .moreCount,
        ).toBeUndefined();
        expect(
            phoneNav(
                teamNavItems(
                    signals({ openAlertCount: 51, securityActionNeeded: 4 }),
                ),
            ).moreCount,
        ).toBe('51');
    });
});

describe('teamNavItems: a running import (D134)', () => {
    it('shows a running import under Search with its count, and a dot while it needs attention', () => {
        const running = {
            id: 'irn_1',
            status: 'running' as const,
            label: 'Import from Railway',
            projectsReady: 2,
            projectsTotal: 5,
            href: '/imports/irn_1',
        };
        const start = navGroup(
            teamNavItems(signals({ import: running })),
            'start',
        );

        expect(start.map((item) => [item.title, item.meta, item.dot])).toEqual([
            ['Import from Railway', '2/5', undefined],
        ]);
        expect(
            navGroup(
                teamNavItems(
                    signals({ import: { ...running, status: 'needs_you' } }),
                ),
                'start',
            )[0].dot,
        ).toBe('Needs input');
        expect(navGroup(teamNavItems(signals()), 'start')).toEqual([]);
    });
});
