import { expect, test } from 'vite-plus/test';
import { mergeNewest, timeKey } from './order';
import type { LogEntry } from './types';

const line = (id: string, time: string): LogEntry => ({
    id,
    time,
    level: 'info',
    service: 'web',
    message: id,
});

test('times sort by nanoseconds, with and without a fraction', () => {
    const times = [
        '2026-12-28T10:00:05.9Z',
        '2026-12-28T10:00:05Z',
        '2026-12-28T10:00:05.000000002Z',
        '2026-12-28T11:00:05.5+01:00',
    ];

    expect(
        [...times].sort((a, b) => (timeKey(a) < timeKey(b) ? -1 : 1)),
    ).toEqual([times[1], times[2], times[3], times[0]]);
});

test('live lines go where their time belongs, each once', () => {
    const current = [
        line('9-0', '2026-12-28T10:00:09Z'),
        line('7-1', '2026-12-28T10:00:05Z'),
        line('7-0', '2026-12-28T10:00:05Z'),
    ];
    const incoming = [
        line('12-0', '2026-12-28T10:00:10Z'),
        line('11-0', '2026-12-28T10:00:07.5Z'),
        line('10-0', '2026-12-28T10:00:05Z'),
        line('7-1', '2026-12-28T10:00:05Z'),
        line('10-1', '2026-12-28T10:00:01Z'),
    ];

    expect(mergeNewest(current, incoming).map((entry) => entry.id)).toEqual([
        '12-0',
        '9-0',
        '11-0',
        '10-0',
        '7-1',
        '7-0',
        '10-1',
    ]);
    expect(mergeNewest([], incoming)).toHaveLength(5);
});
