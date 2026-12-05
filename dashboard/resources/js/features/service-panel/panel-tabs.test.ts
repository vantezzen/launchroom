import { describe, expect, it } from 'vitest';
import { overflowOf, panelTabs, scrollToReveal } from './panel-tabs';

describe('overflowOf', () => {
    it('fades only the edges with tabs past them', () => {
        expect(overflowOf(0, 350, 350)).toEqual({ start: false, end: false });
        expect(overflowOf(0, 350, 520)).toEqual({ start: false, end: true });
        expect(overflowOf(80, 350, 520)).toEqual({ start: true, end: true });
        expect(overflowOf(170, 350, 520)).toEqual({ start: true, end: false });
    });
});

describe('scrollToReveal', () => {
    const row = { scrollLeft: 0, width: 350 };

    it('leaves a visible tab alone', () => {
        expect(scrollToReveal({ left: 100, width: 60 }, row)).toBeNull();
    });

    it('scrolls a tab cut at the right end fully into view', () => {
        // "Settings" at 330 px on a 350 px phone row.
        expect(scrollToReveal({ left: 330, width: 60 }, row)).toBe(64);
    });

    it('scrolls back to a tab left of the view', () => {
        expect(
            scrollToReveal(
                { left: 10, width: 80 },
                { scrollLeft: 120, width: 350 },
            ),
        ).toBe(0);
    });
});

describe('panelTabs', () => {
    it('puts Variables right after Logs and Settings last', () => {
        expect(
            panelTabs({
                canCommands: true,
                canConsole: true,
                canData: false,
            }).map((tab) => tab.label),
        ).toEqual([
            'Deployments',
            'Logs',
            'Variables',
            'Commands',
            'Console',
            'Settings',
        ]);
        expect(
            panelTabs({
                canCommands: false,
                canConsole: false,
                canData: true,
            }).map((tab) => tab.id),
        ).toEqual(['deployments', 'logs', 'variables', 'data', 'settings']);
    });
});
