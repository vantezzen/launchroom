import { readFileSync } from 'node:fs';
import { describe, expect, test } from 'vite-plus/test';
import {
    formatTime,
    frequencyOf,
    fromBuilder,
    isValidTimeZone,
    nextRuns,
    normalizeCron,
    parseCron,
    parseTime,
    toBuilder,
    withFrequency,
} from './cron';

type Vectors = {
    accept: string[];
    refuse: string[];
    next: { cron: string; timeZone: string; from: string; runs: string[] }[];
    timeZones: { valid: string[]; invalid: string[] };
    macros: { macro: string; cron: string; from: string; runs: string[] }[];
};

// launchroomd's cron vectors, also read by the Go cronexpr and PHP CronGrammar tests.
const vectors = JSON.parse(
    readFileSync(
        new URL('../../../../../protocol/fixtures/cron.json', import.meta.url),
        'utf8',
    ),
) as Vectors;

describe('parseCron matches launchroomd', () => {
    test.each(vectors.accept)('accepts %j', (cron) => {
        expect(parseCron(cron)).toHaveProperty('cron');
    });

    test.each(vectors.refuse)('refuses %j', (cron) => {
        expect(parseCron(cron)).toHaveProperty('error');
    });
});

test.each(vectors.next)('next runs of $cron in $timeZone', (vector) => {
    const parsed = parseCron(vector.cron);

    if (!('cron' in parsed)) {
        throw new Error(parsed.error);
    }

    const from = Date.parse(vector.from);
    const runs = nextRuns(parsed.cron, vector.timeZone, 5, from);
    // The preview looks five years ahead at most; launchroomd keeps looking.
    const horizon = from + 5 * 366 * 24 * 60 * 60_000;

    expect(runs.map((run) => run.getTime())).toEqual(
        vector.runs.map((run) => Date.parse(run)).filter((at) => at < horizon),
    );
});

test('time zones', () => {
    for (const zone of vectors.timeZones.valid) {
        expect(isValidTimeZone(zone), zone).toBe(true);
    }

    for (const zone of vectors.timeZones.invalid) {
        expect(isValidTimeZone(zone), zone).toBe(false);
    }
});

describe('the schedule builder', () => {
    test('reads the shapes it can show and writes them back', () => {
        for (const cron of [
            '*/5 * * * *',
            '* * * * *',
            '0 * * * *',
            '15 */6 * * *',
            '30 3 * * *',
            '0 9 * * 1-5',
            '15 6 * * 2,4',
            '0 10 * * 0,6',
            '0 0 1 * *',
        ]) {
            const builder = toBuilder(cron);

            expect(builder, cron).not.toBeNull();
            expect(fromBuilder(builder!)).toBe(cron);
        }
    });

    test('reads weekdays as a list', () => {
        expect(toBuilder('15 6 * * 2,4')).toEqual({
            every: 'days',
            hour: 6,
            minute: 15,
            weekdays: [2, 4],
        });
        expect(toBuilder('0 9 * * 0-6')).toEqual({
            every: 'days',
            hour: 9,
            minute: 0,
            weekdays: [],
        });
    });

    test('leaves the rest to the cron field', () => {
        expect(toBuilder('0 9-17 * * *')).toBeNull();
        expect(toBuilder('0 0 1 1 *')).toBeNull();
        expect(toBuilder('0,30 * * * *')).toBeNull();
        expect(toBuilder('0 0 1 * 1')).toBeNull();
    });

    test('writes weekday runs as ranges', () => {
        expect(
            fromBuilder({
                every: 'days',
                hour: 9,
                minute: 0,
                weekdays: [1, 2, 3, 5],
            }),
        ).toBe('0 9 * * 1-3,5');
    });
});

describe('how often follows the weekday chips', () => {
    const days = (weekdays: number[]) =>
        ({ every: 'days', hour: 3, minute: 30, weekdays }) as const;

    test('names every day, weekdays and custom days', () => {
        expect(frequencyOf(days([]))).toBe('daily');
        expect(frequencyOf(days([0, 1, 2, 3, 4, 5, 6]))).toBe('daily');
        expect(frequencyOf(days([5, 4, 3, 2, 1]))).toBe('weekdays');
        expect(frequencyOf(days([1, 3, 5]))).toBe('some_days');
        expect(frequencyOf({ every: 'hours', step: 2, minute: 0 })).toBe(
            'hours',
        );
    });

    test('switching keeps the time and sets the chips', () => {
        expect(withFrequency('weekdays', days([]))).toEqual(
            days([1, 2, 3, 4, 5]),
        );
        expect(withFrequency('daily', days([1, 3]))).toEqual(days([]));
        expect(withFrequency('some_days', days([]))).toEqual(days([1]));
        expect(withFrequency('some_days', days([2, 4]))).toEqual(days([2, 4]));
        expect(withFrequency('month', days([1]))).toEqual({
            every: 'month',
            day: 1,
            hour: 3,
            minute: 30,
        });
        expect(fromBuilder(withFrequency('weekdays', days([])))).toBe(
            '30 3 * * 1-5',
        );
    });

    test('round-trips with the chips', () => {
        const picked = days([1, 2, 3, 4, 5]);

        expect(frequencyOf(withFrequency(frequencyOf(picked), picked))).toBe(
            'weekdays',
        );
    });
});

describe('times are 24 h', () => {
    test('parses and formats', () => {
        expect(parseTime('3:30')).toEqual({ hour: 3, minute: 30 });
        expect(parseTime('15.05')).toEqual({ hour: 15, minute: 5 });
        expect(parseTime('24:00')).toBeNull();
        expect(parseTime('3:3')).toBeNull();
        expect(parseTime('3:30 PM')).toBeNull();
        expect(formatTime(3, 5)).toBe('03:05');
    });
});

// D131: macros are stored expanded; the expansion runs as launchroomd's vectors say.
test.each(vectors.macros)('$macro expands to $cron', (vector) => {
    expect(normalizeCron(` ${vector.macro.toUpperCase()} `)).toBe(vector.cron);

    const parsed = parseCron(normalizeCron(vector.macro));

    if (!('cron' in parsed)) {
        throw new Error(parsed.error);
    }

    const runs = nextRuns(
        parsed.cron,
        'UTC',
        vector.runs.length,
        Date.parse(vector.from),
    );
    expect(runs.map((run) => run.toISOString().replace('.000Z', 'Z'))).toEqual(
        vector.runs,
    );
});
