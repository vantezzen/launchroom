import { describe, expect, it } from 'vitest';
import { foldPlacementRules, placementHeadline, replicaCount } from './scaling';

describe('replica words', () => {
    it('counts in the singular and plural', () => {
        expect(replicaCount(1)).toBe('1 replica');
        expect(replicaCount(3)).toBe('3 replicas');
    });

    it('says one replica doesn’t fit and several don’t', () => {
        expect(
            placementHeadline({ replicas: 1, fits: false, servers: [] }),
        ).toBe('1 replica doesn’t fit');
        expect(
            placementHeadline({ replicas: 2, fits: false, servers: [] }),
        ).toBe('2 replicas don’t fit');
    });

    it('names where they run, or says scaled to zero', () => {
        expect(
            placementHeadline({
                replicas: 2,
                fits: true,
                servers: ['fra-1', 'fra-2'],
            }),
        ).toBe('2 replicas on fra-1, fra-2');
        expect(
            placementHeadline({ replicas: 1, fits: true, servers: [] }),
        ).toBe('1 replica');
        expect(
            placementHeadline({ replicas: 0, fits: false, servers: [] }),
        ).toBe('Scaled to zero');
    });
});

describe('where it may run', () => {
    it('folds with one eligible server and no rules', () => {
        expect(
            foldPlacementRules({
                eligibleServers: 1,
                labels: 0,
                hasError: false,
            }),
        ).toBe(true);
        expect(
            foldPlacementRules({
                eligibleServers: 2,
                labels: 0,
                hasError: false,
            }),
        ).toBe(false);
        expect(
            foldPlacementRules({
                eligibleServers: 1,
                labels: 1,
                hasError: false,
            }),
        ).toBe(false);
        expect(
            foldPlacementRules({
                eligibleServers: 1,
                labels: 0,
                hasError: true,
            }),
        ).toBe(false);
    });
});
