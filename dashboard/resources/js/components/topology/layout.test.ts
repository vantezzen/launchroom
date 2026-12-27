import { describe, expect, test } from 'vite-plus/test';
import { lanePaths, layoutTopology, placeLabels } from './layout';

const item = (id: string, height = 100) => ({ id, height });
const link = (from: string, to: string, kind = 'connected') => ({
    key: `${from}-${to}`,
    from,
    to,
    kind,
});

const noOverlap = (boxes: { y: number; h: number }[]) =>
    boxes.every(
        (box, i) => i === 0 || box.y >= boxes[i - 1].y + boxes[i - 1].h,
    );

describe('layoutTopology', () => {
    test('columns when they fit, else one stacked column in the given order', () => {
        const columns = [[item('disk')], [item('web')], [item('nas')]];
        const wide = layoutTopology({ columns, width: 1060 });
        expect(wide.columns).toBe(true);
        expect(wide.boxes.get('disk')?.x).toBeLessThan(
            wide.boxes.get('web')?.x ?? 0,
        );

        const narrow = layoutTopology({
            columns,
            stack: [[item('web'), item('disk')], [item('nas')]],
            width: 310,
        });
        expect(narrow.columns).toBe(false);
        expect(
            [...narrow.boxes]
                .sort(([, a], [, b]) => a.y - b.y)
                .map(([id]) => id),
        ).toEqual(['web', 'disk', 'nas']);
        expect(
            Math.max(...[...narrow.boxes.values()].map((b) => b.x + b.w)),
        ).toBeLessThanOrEqual(310);
    });

    test('a shared storage sits at the middle of its servers', () => {
        const { boxes } = layoutTopology({
            columns: [[item('a'), item('b'), item('c')], [item('nas')]],
            links: [link('a', 'nas'), link('b', 'nas')],
            main: 0,
            width: 1060,
        });
        const middle = (id: string) => (boxes.get(id)?.y ?? 0) + 50;
        expect(middle('nas')).toBe((middle('a') + middle('b')) / 2);
    });

    test('storages of one server spread out without overlap', () => {
        const disks = ['d1', 'd2', 'd3', 'd4'];
        const { boxes, height } = layoutTopology({
            columns: [[item('a'), item('b')], disks.map((id) => item(id))],
            links: [
                link('a', 'd1'),
                link('a', 'd2'),
                link('a', 'd3'),
                link('b', 'd4'),
            ],
            main: 0,
            width: 1060,
        });
        const placed = disks.map((id) => boxes.get(id)!);
        expect(noOverlap(placed)).toBe(true);
        expect(Math.min(...[...boxes.values()].map((b) => b.y))).toBe(8);
        expect(
            Math.max(...[...boxes.values()].map((b) => b.y + b.h)),
        ).toBeLessThanOrEqual(height);
    });
});

test('a label takes the first text that fits, and none when stacked', () => {
    const columns = [[item('a')], [item('b')]];
    const line = {
        ...link('a', 'b'),
        texts: ['12 ms, 480 Mbit/s and much more', '12 ms'],
    };
    const labels = (width: number) =>
        placeLabels([line], layoutTopology({ columns, width }));
    expect(labels(700).map((label) => label.text)).toEqual(['12 ms']);
    expect(labels(310)).toEqual([]);
});

test('lanes: shared per storage or by the disks of one server, apart where they overlap', () => {
    const layout = {
        columns: false,
        height: 700,
        boxes: new Map(
            ['a', 'disk', 'disk2', 'b', 'nas', 'nas2'].map((id, i) => [
                id,
                { x: 28, y: i * 120, w: 280, h: 100 },
            ]),
        ),
    };
    const paths = lanePaths(
        [
            link('a', 'disk'),
            link('a', 'disk2'),
            link('a', 'nas'),
            link('b', 'nas'),
            link('a', 'nas2'),
            link('b', 'nas2', 'lost'),
        ],
        layout,
    );
    const lane = (key: string) => /Q([\d.-]+) /.exec(paths.get(key) ?? '')?.[1];
    expect(lane('a-disk')).toBe(lane('a-disk2'));
    expect(lane('a-nas')).toBe(lane('b-nas'));
    expect(new Set(['a-disk', 'a-nas', 'a-nas2'].map(lane)).size).toBe(3);
    expect(lane('b-nas2')).not.toBe(lane('a-nas2'));
});
