import { describe, expect, test } from 'vitest';
import { framesFor, groupOf } from './groups';
import type { GroupId } from './groups';

const node = (
    id: string,
    group: GroupId,
    x: number,
    y: number,
): {
    id: string;
    group: GroupId;
    x: number;
    y: number;
    width: number;
    height: number;
} => ({ id, group, x, y, width: 264, height: 120 });

describe('groupOf', () => {
    const base = {
        kind: 'app',
        domain: null,
    } as unknown as App.Data.Canvas.CanvasNodeData;

    test('services without an address are Internal, not "App"', () => {
        expect(groupOf({ ...base, kind: 'image', domain: null })).toBe(
            'internal',
        );
        expect(groupOf({ ...base, kind: 'cron', domain: 'x.test' })).toBe(
            'internal',
        );
        expect(groupOf({ ...base, kind: 'worker', domain: null })).toBe(
            'internal',
        );
    });

    test('an address makes a service Public, a database is Data', () => {
        expect(groupOf({ ...base, kind: 'app', domain: 'shop.test' })).toBe(
            'public',
        );
        expect(groupOf({ ...base, kind: 'database', domain: null })).toBe(
            'data',
        );
    });
});

describe('framesFor', () => {
    test('one group on the canvas draws nothing', () => {
        expect(
            framesFor([node('a', 'public', 0, 0), node('b', 'public', 0, 200)]),
        ).toEqual([]);
    });

    test('groups of two or more get a box, a group of one only its heading', () => {
        const frames = framesFor([
            node('web', 'public', 0, 0),
            node('api', 'public', 0, 200),
            node('postgres', 'data', 600, 0),
        ]);

        expect(
            frames.map(({ id, count, framed }) => ({ id, count, framed })),
        ).toEqual([
            { id: 'public', count: 2, framed: true },
            { id: 'data', count: 1, framed: false },
        ]);
    });

    test('a box hugs its members with room for the heading', () => {
        const [frame] = framesFor([
            node('web', 'public', 100, 100),
            node('api', 'public', 100, 300),
            node('postgres', 'data', 800, 100),
        ]);

        expect(frame).toMatchObject({
            x: 76,
            y: 42,
            width: 264 + 48,
            height: 200 + 120 + 48 + 34,
        });
    });

    test('overlapping groups draw no frames at all', () => {
        expect(
            framesFor([
                node('web', 'public', 0, 0),
                node('api', 'public', 0, 400),
                node('postgres', 'data', 0, 200),
            ]),
        ).toEqual([]);
    });
});
