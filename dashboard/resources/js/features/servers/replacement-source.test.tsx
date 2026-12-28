import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, test } from 'vite-plus/test';
import { ReplacementSourceText } from './replacement-source';

type Item = App.Data.Servers.ReplacementPlanItemData;

const LOST_AT = '2026-12-28T12:00:00Z';
const dump = {
    snapshot: 'abababab',
    pointInTime: false,
    restoresTo: '2026-12-27T22:00:00Z',
    completeTo: null,
};
const archive = {
    snapshot: 'cdcdcdcd',
    pointInTime: true,
    restoresTo: '2026-12-28T09:00:00Z',
    completeTo: '2026-12-28T11:59:00Z',
};
const item = (overrides: Partial<Item>): Item => ({
    instanceId: 'ins_1',
    name: 'postgres',
    stateful: true,
    restore: dump,
    fallback: null,
    reason: null,
    archiveReason: null,
    ...overrides,
});
const text = (value: Item, refusal?: string) =>
    renderToStaticMarkup(
        <ReplacementSourceText
            item={value}
            refusal={refusal}
            lastSeenAt={LOST_AT}
        />,
    ).replace(/<[^>]+>/g, ' ');

describe('ReplacementSourceText', () => {
    test('a backup names how much is lost', () => {
        expect(text(item({}))).toContain(
            'Loses the last 14 h before the server failed.',
        );
    });

    test('archived changes lose about a minute', () => {
        const shown = text(item({ restore: archive, fallback: dump }));

        expect(shown).toContain('Newest archived change from');
        expect(shown).toContain('Loses about the last minute');
    });

    test('an archive last checked before the server’s last contact loses more', () => {
        const checked = { ...archive, completeTo: '2026-12-28T11:46:00Z' };

        expect(text(item({ restore: checked, fallback: dump }))).toContain(
            'Loses up to the last 14 min before the server failed.',
        );
    });

    test('an archive that had fallen behind loses everything after its newest change', () => {
        const behind = { ...archive, completeTo: null };

        expect(text(item({ restore: behind, fallback: dump }))).toContain(
            'Loses the last 3 h before the server failed.',
        );
    });

    test('a server that can’t replay falls back to the backup and says why', () => {
        const shown = text(
            item({ restore: archive, fallback: dump }),
            'arm-1 has a different processor type.',
        );

        expect(shown).toContain('Loses the last 14 h');
        expect(shown).toContain(
            'Point-in-time recovery can’t be used: arm-1 has a different processor type.',
        );
    });

    test('without a backup it starts empty', () => {
        expect(text(item({ restore: null }))).toContain('starts empty');
    });
});
