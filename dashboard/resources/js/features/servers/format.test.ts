import { describe, expect, it } from 'vitest';
import {
    formatFreeOf,
    formatOf,
    formatSize,
    formatUsedOf,
    offlineAction,
    offlineFor,
} from '@/features/servers/format';

const now = Date.parse('2026-11-21T12:00:00Z');
const ago = (seconds: number) => new Date(now - seconds * 1000).toISOString();

describe('one rounding rule for server sizes', () => {
    it('keeps one decimal under 10 and none from 10', () => {
        expect(formatSize(4.1 * 1024)).toBe('4.1 GB');
        expect(formatSize(287.5 * 1024)).toBe('288 GB');
        expect(formatSize(512)).toBe('512 MB');
    });

    it('says the same disk the same way on every surface', () => {
        const totalMb = 284_570; // 277.9 GB as the host reports it
        const freeMb = 75_059; // 73.3 GB

        expect(formatFreeOf(freeMb, totalMb)).toBe('73 GB free of 278 GB');
        expect(formatOf(totalMb - freeMb, totalMb)).toBe('205 of 278 GB');
        expect(formatUsedOf(9.3 * 1024, 12 * 1024)).toBe('9.3 / 12 GB');
    });

    it('never shows negative free space', () => {
        expect(formatFreeOf(-5, 1024)).toBe('0 MB free of 1.0 GB');
    });
});

describe('offline servers', () => {
    it('says how long in words', () => {
        expect(offlineFor(ago(26 * 86_400 + 3600), now)).toBe('26 days');
        expect(offlineFor(ago(3600), now)).toBe('1 hour');
        expect(offlineFor(ago(90), now)).toBe('1 minute');
        expect(offlineFor(ago(12), now)).toBe('12 seconds');
        expect(offlineFor(null, now)).toBeNull();
    });

    it('suggests what to check first, then replacing after a day', () => {
        expect(offlineAction(ago(30 * 60), now)).toBe('check');
        expect(offlineAction(ago(23 * 3600), now)).toBe('check');
        expect(offlineAction(ago(26 * 86_400), now)).toBe('replace');
        expect(offlineAction(null, now)).toBe('replace');
    });
});
