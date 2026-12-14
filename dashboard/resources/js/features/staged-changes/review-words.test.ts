import { describe, expect, it } from 'vitest';
import { applyLabel, discardLabel, shortGapLines } from './review-words';

const group = (
    name: string,
    serviceId: string | null = `svc_${name}`,
): App.Data.StagedChanges.StagedServiceData =>
    ({
        serviceId,
        name,
        slug: serviceId ? name : null,
        effect: 'restart',
        items: [],
        note: null,
    }) as App.Data.StagedChanges.StagedServiceData;

const changes = (
    patch: Partial<App.Data.StagedChanges.StagedChangesData>,
): App.Data.StagedChanges.StagedChangesData =>
    ({
        count: 1,
        neverDeployed: false,
        groups: [group('web')],
        shortGaps: [],
        ...patch,
    }) as App.Data.StagedChanges.StagedChangesData;

describe('applyLabel', () => {
    it('names the count, the first deploy and the short gap', () => {
        expect(applyLabel(changes({ count: 3 }), false)).toBe(
            'Apply 3 changes',
        );
        expect(applyLabel(changes({}), false)).toBe('Apply 1 change');
        expect(applyLabel(changes({ neverDeployed: true }), true)).toBe(
            'Deploy',
        );
        expect(applyLabel(changes({}), true)).toBe('Apply with a short gap');
    });
});

describe('discardLabel', () => {
    it('names the one service', () => {
        expect(discardLabel(changes({ count: 2 }))).toBe(
            'Discard web’s changes',
        );
    });

    it('counts across services', () => {
        expect(
            discardLabel(
                changes({ count: 4, groups: [group('web'), group('api')] }),
            ),
        ).toBe('Discard all 4 changes');
        expect(
            discardLabel(
                changes({
                    count: 1,
                    groups: [group('Shared variables', null)],
                }),
            ),
        ).toBe('Discard 1 change');
    });
});

describe('shortGapLines', () => {
    it('explains one service that needs the gap', () => {
        const lines = shortGapLines([
            {
                serviceId: 'svc_web',
                name: 'web',
                serverName: 'fra-1',
                allowed: false,
            },
        ]);

        expect(lines.ask).toEqual(['svc_web']);
        expect(lines.title).toBe('web updates with a short gap');
        expect(lines.body).toBe(
            'fra-1 has room for one copy of it. The update stops the old one first, so it is offline for a few seconds.',
        );
        expect(lines.allowed).toBeNull();
    });

    it('mentions services whose settings allow it', () => {
        const lines = shortGapLines([
            {
                serviceId: 'svc_api',
                name: 'api',
                serverName: 'fra-1',
                allowed: true,
            },
        ]);

        expect(lines.ask).toEqual([]);
        expect(lines.allowed).toBe(
            'api stops for a few seconds while updating, as its settings allow.',
        );
    });
});
