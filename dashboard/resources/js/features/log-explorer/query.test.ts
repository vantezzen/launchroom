import { expect, test } from 'vite-plus/test';
import {
    clearFilters,
    hasFilter,
    keepOnly,
    matchesQuery,
    parseLogQuery,
    removeFilter,
    serializeLogQuery,
    setFilter,
} from './query';

test('setFilter adds a filter and flips its polarity', () => {
    const only = setFilter('timeout', 'service', 'api', false);

    expect(only).toBe('service:api timeout');
    expect(setFilter(only, 'service', 'api', true)).toBe(
        '-service:api timeout',
    );
    expect(hasFilter('-server:"eu 1"', 'server', 'eu 1', true)).toBe(true);
});

test('keepOnly drops text and the other keys', () => {
    expect(
        keepOnly('service:api level:error deployment:abc1234 "boom"', [
            'service',
            'deployment',
        ]),
    ).toBe('service:api deployment:abc1234');
});

test('removeFilter and clearFilters keep the text', () => {
    expect(
        removeFilter('-service:api level:error boom', 'service', 'api'),
    ).toBe('level:error boom');
    expect(clearFilters('-service:api level:error boom')).toBe('boom');
});

test('a leading minus excludes text, quotes keep it literal', () => {
    const query = parseLogQuery(
        'boom -Timeout -"connection refused" "-1" --force - -level:debug',
    );

    expect(query).toEqual({
        filters: [{ key: 'level', value: 'debug', negated: true }],
        text: ['boom', '-1', '--force', '-'],
        excluded: ['timeout', 'connection refused'],
    });
    expect(parseLogQuery(serializeLogQuery(query))).toEqual(query);

    const line = (message: string) => ({
        id: '1-0',
        time: '',
        level: 'info' as const,
        service: 'web',
        message,
    });
    const without = parseLogQuery('get -launchroom-health/');

    expect(matchesQuery(line('GET /orders 200'), without)).toBe(true);
    expect(
        matchesQuery(line('GET /health 200 launchroom-health/1'), without),
    ).toBe(false);
});
