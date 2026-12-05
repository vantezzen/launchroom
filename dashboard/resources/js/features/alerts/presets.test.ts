import { describe, expect, it } from 'vite-plus/test';
import {
    enabledSummary,
    presetOf,
    rowsFor,
    thresholdSentence,
} from './presets';

const rules = [
    {
        rule: 'deploy_failed',
        recommended: true,
        critical: true,
        thresholdDefault: null,
        durationDefault: null,
    },
    {
        rule: 'cpu_high',
        recommended: true,
        critical: false,
        thresholdDefault: 90,
        durationDefault: 10,
    },
    {
        rule: 'service_crashed',
        recommended: false,
        critical: false,
        thresholdDefault: null,
        durationDefault: null,
    },
] as const satisfies Parameters<typeof rowsFor>[0];

describe('notification presets', () => {
    it('sets each rule to its default for Recommended', () => {
        expect(rowsFor([...rules], 'recommended')).toEqual([
            {
                rule: 'deploy_failed',
                enabled: true,
                threshold: null,
                duration: null,
            },
            { rule: 'cpu_high', enabled: true, threshold: 90, duration: 10 },
            {
                rule: 'service_crashed',
                enabled: false,
                threshold: null,
                duration: null,
            },
        ]);
    });

    it('keeps only the critical rules for Only critical', () => {
        expect(
            rowsFor([...rules], 'critical').map((row) => row.enabled),
        ).toEqual([true, false, false]);
    });

    it('recognises a preset and calls anything else custom', () => {
        const recommended = rowsFor([...rules], 'recommended');

        expect(presetOf([...rules], recommended)).toBe('recommended');
        expect(presetOf([...rules], rowsFor([...rules], 'critical'))).toBe(
            'critical',
        );
        expect(
            presetOf(
                [...rules],
                [
                    recommended[0],
                    { ...recommended[1], threshold: 80 },
                    recommended[2],
                ],
            ),
        ).toBe('custom');
        expect(
            presetOf(
                [...rules],
                [
                    recommended[0],
                    recommended[1],
                    { ...recommended[2], enabled: true },
                ],
            ),
        ).toBe('custom');
    });

    it('says a threshold as one sentence', () => {
        expect(
            thresholdSentence(
                { rule: 'cpu_high', thresholdUnit: '%' },
                { threshold: 90, duration: 10 },
            ),
        ).toBe('Above 90 % for 10 min');
        expect(
            thresholdSentence(
                { rule: 'disk_full', thresholdUnit: '%' },
                { threshold: 85, duration: null },
            ),
        ).toBe('More than 85 % full');
        expect(
            thresholdSentence(
                { rule: 'certificate_expiring', thresholdUnit: 'days' },
                { threshold: 14, duration: null },
            ),
        ).toBe('Less than 14 days left');
        expect(
            thresholdSentence(
                { rule: 'deploy_failed', thresholdUnit: null },
                { threshold: null, duration: null },
            ),
        ).toBeNull();
        expect(enabledSummary(rowsFor([...rules], 'recommended'))).toBe(
            '2 of 3 on',
        );
    });
});
