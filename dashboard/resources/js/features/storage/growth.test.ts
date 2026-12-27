import { describe, expect, test } from 'vite-plus/test';
import { predict } from './growth';

const DAY = 24 * 3600_000;
const start = Date.parse('2026-12-01T00:00:00Z');

const growth = (
    patch: Partial<App.Data.Servers.DiskGrowthData> = {},
): App.Data.Servers.DiskGrowthData => ({
    disk: 'fast-disk',
    totalMb: 200,
    points: [0, 1, 2].map((day) => ({
        at: new Date(start + day * DAY).toISOString(),
        usedMb: 100 + day * 20,
        serviceMb: null,
    })),
    perDayMb: 20,
    service: null,
    servicePerDayMb: null,
    serviceGrows: false,
    ...patch,
});

describe('the prediction of a disk', () => {
    test('runs from the last recorded point until the disk is full', () => {
        const prediction = predict(growth());

        expect(prediction?.daysLeft).toBe(3);
        expect(prediction?.fullAt).toBe(start + 5 * DAY);
        expect(prediction?.points[0]).toEqual({ t: start + 2 * DAY, v: 140 });
        expect(prediction?.points.at(-1)).toEqual({
            t: start + 5 * DAY,
            v: 200,
        });
    });

    test('shows a direction without a date when that is far away', () => {
        const prediction = predict(growth({ perDayMb: 1 }));

        expect(prediction?.fullAt).toBeNull();
        expect(prediction?.points.at(-1)).toEqual({
            t: start + 9 * DAY,
            v: 147,
        });
    });

    test('a full disk is full now', () => {
        expect(predict(growth({ totalMb: 140 }))?.daysLeft).toBe(0);
    });

    test.each([null, 0, -5])('is missing at %s a day', (perDayMb) => {
        expect(predict(growth({ perDayMb }))).toBeNull();
    });
});
