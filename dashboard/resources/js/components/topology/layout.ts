export type Pt = { x: number; y: number };
export type Box = { x: number; y: number; w: number; h: number };
export type Curve = { p0: Pt; p1: Pt; p2: Pt; p3: Pt };

/** A node as the layout sees it. */
export type Item = {
    id: string;
    height: number;
    /** Keeps this width in columns and stacked; the others share the room. */
    width?: number;
};

export type Link = { from: string; to: string };

export type Layout = {
    /** False: one stacked column, with the lines in the gutter on its left. */
    columns: boolean;
    boxes: Map<string, Box>;
    height: number;
};

const NODE_W = 248;
const MIN_NODE_W = 200;
const STACKED_W = 360;
const MIN_GAP = 56;
const MAX_GAP = 128;
const GAP_Y = 14;
const ROW_GAP = 26;
const GUTTER = 28;
const LABEL_H = 20;

/**
 * Columns side by side when all fit, else one stacked column. Without
 * `main` every column is centred on its own. With it that column is, and
 * the nodes of the others sit next to the ones they are linked to.
 */
export function layoutTopology({
    columns,
    stack = columns,
    links = [],
    main = null,
    width,
}: {
    columns: Item[][];
    /** The groups of the stacked column, when they differ from the columns. */
    stack?: Item[][];
    links?: Link[];
    main?: number | null;
    width: number;
}): Layout {
    const boxes = new Map<string, Box>();

    if (width <= 0 || columns.length === 0) {
        return { columns: false, boxes, height: 0 };
    }

    const available = width - GUTTER * 2;
    const fixed = columns.map((column) =>
        Math.max(0, ...column.map((item) => item.width ?? 0)),
    );
    const flexible = fixed.filter((w) => w === 0).length;
    const nodeW = Math.min(
        NODE_W,
        (available -
            fixed.reduce((sum, w) => sum + w, 0) -
            (columns.length - 1) * MIN_GAP) /
            Math.max(1, flexible),
    );

    if (nodeW < MIN_NODE_W) {
        let y = 0;

        stack.forEach((group, g) => {
            group.forEach((item, i) => {
                boxes.set(item.id, {
                    x: GUTTER,
                    y,
                    w: item.width ?? Math.min(width - GUTTER, STACKED_W),
                    h: item.height,
                });
                y +=
                    item.height +
                    (i === group.length - 1 && g < stack.length - 1
                        ? ROW_GAP
                        : GAP_Y);
            });
        });

        return { columns: false, boxes, height: y - GAP_Y };
    }

    const centred = (column: Item[]) => {
        const tops: number[] = [];
        let y = -blockHeight(column) / 2;

        for (const item of column) {
            tops.push(y);
            y += item.height + GAP_Y;
        }

        return tops;
    };
    const centres = new Map<string, number>();

    if (main !== null) {
        const tops = centred(columns[main]);
        columns[main].forEach((item, i) =>
            centres.set(item.id, tops[i] + item.height / 2),
        );
    }

    const tops = columns.map((column, c) =>
        main === null || c === main
            ? centred(column)
            : beside(
                  column,
                  column.map((item) => centreOf(item.id, links, centres)),
              ),
    );
    const all = columns.flatMap((column, c) =>
        column.map((item, i) => ({ top: tops[c][i], height: item.height })),
    );
    const first = Math.min(...all.map((item) => item.top));
    const last = Math.max(...all.map((item) => item.top + item.height));

    const widths = fixed.map((w) => w || nodeW);
    const used = widths.reduce((sum, w) => sum + w, 0);
    // A single column sits centred; more spread out evenly.
    const gap =
        columns.length > 1
            ? Math.min(MAX_GAP, (available - used) / (columns.length - 1))
            : 0;
    let x = GUTTER + (available - used - gap * (columns.length - 1)) / 2;

    columns.forEach((column, c) => {
        column.forEach((item, i) =>
            boxes.set(item.id, {
                x: Math.round(x),
                y: Math.round(tops[c][i] - first + 8),
                w: widths[c],
                h: item.height,
            }),
        );
        x += widths[c] + gap;
    });

    return { columns: true, boxes, height: Math.round(last - first + 16) };
}

function blockHeight(column: Item[]): number {
    return column.reduce((sum, item) => sum + item.height + GAP_Y, -GAP_Y);
}

/** The middle of what a node is linked to, or null. */
function centreOf(
    id: string,
    links: Link[],
    centres: Map<string, number>,
): number | null {
    const linked = links.flatMap((link) => {
        const other =
            link.from === id ? link.to : link.to === id ? link.from : null;
        const centre = other === null ? undefined : centres.get(other);

        return centre === undefined ? [] : [centre];
    });

    return linked.length === 0
        ? null
        : linked.reduce((sum, y) => sum + y, 0) / linked.length;
}

/**
 * Tops for a column whose nodes want to sit at `wanted` (their middle): in
 * order, without overlap, and as close as that allows. Nodes that would
 * overlap form a block, which sits at the average of what they want.
 */
function beside(column: Item[], wanted: (number | null)[]): number[] {
    type Block = { sum: number; count: number; items: number };
    const offsets: number[] = [];
    let offset = 0;

    for (const item of column) {
        offsets.push(offset);
        offset += item.height + GAP_Y;
    }

    const last = wanted.findLast((y) => y !== null) ?? 0;
    const blocks: Block[] = [];

    column.forEach((item, i) => {
        blocks.push({
            sum: (wanted[i] ?? last) - item.height / 2 - offsets[i],
            count: 1,
            items: 1,
        });

        while (blocks.length > 1) {
            const b = blocks[blocks.length - 1];
            const a = blocks[blocks.length - 2];

            if (a.sum / a.count <= b.sum / b.count) {
                break;
            }

            blocks.splice(-2, 2, {
                sum: a.sum + b.sum,
                count: a.count + b.count,
                items: a.items + b.items,
            });
        }
    });

    return blocks
        .flatMap((block) =>
            Array.from({ length: block.items }, () => block.sum / block.count),
        )
        .map((base, i) => base + offsets[i]);
}

/** The line between two nodes. */
export function curveBetween(a: Box, b: Box, columns: boolean): Curve {
    const ay = a.y + a.h / 2;
    const by = b.y + b.h / 2;

    if (!columns || Math.abs(a.x - b.x) < 1) {
        // Stacked: an arc in the left gutter. Same column: one on its right.
        const x1 = columns ? a.x + a.w : a.x;
        const x2 = columns ? a.x + a.w : b.x;
        const bend = columns
            ? 18 + Math.abs(by - ay) / 6
            : -Math.min(GUTTER - 4, 10 + Math.abs(by - ay) / 12);

        return {
            p0: { x: x1, y: ay },
            p1: { x: x1 + bend, y: ay },
            p2: { x: x2 + bend, y: by },
            p3: { x: x2, y: by },
        };
    }

    const [l, r] = a.x < b.x ? [a, b] : [b, a];
    const x1 = l.x + l.w;
    const y1 = l.y + l.h / 2;
    const x2 = r.x;
    const y2 = r.y + r.h / 2;
    const mid = (x1 + x2) / 2;

    return {
        p0: { x: x1, y: y1 },
        p1: { x: mid, y: y1 },
        p2: { x: mid, y: y2 },
        p3: { x: x2, y: y2 },
    };
}

export function pathOf({ p0, p1, p2, p3 }: Curve): string {
    return `M${p0.x} ${p0.y}C${p1.x} ${p1.y} ${p2.x} ${p2.y} ${p3.x} ${p3.y}`;
}

const LANE_FIRST = 8;
const LANE_GAP = 7;
const LANES = 3;
const STUB_GAP = 8;
const CORNER = 5;

/**
 * Stacked lines as lanes in the gutter: down from the node above, along the
 * lane, into the node below. Lines of one kind share a lane when they lead
 * to the same node, or from one node to nodes only it is linked to. Paths
 * by line key.
 */
export function lanePaths(
    lines: (Link & { key: string; kind: string })[],
    { boxes }: Layout,
): Map<string, string> {
    type Lane = { from: Set<string>; to: Set<string>; at: number };
    const drawn = lines.filter(
        ({ from, to }) => boxes.has(from) && boxes.has(to),
    );
    const middle = (id: string) => {
        const box = boxes.get(id);

        return box ? box.y + box.h / 2 : 0;
    };
    const keyOf = ({ from, to, kind }: (typeof lines)[number]) =>
        drawn.filter((line) => line.to === to).length > 1
            ? `to ${to} ${kind}`
            : `from ${from} ${kind}`;
    const lanes = new Map<string, Lane>();

    for (const line of drawn) {
        const lane = lanes.get(keyOf(line)) ?? {
            from: new Set(),
            to: new Set(),
            at: 0,
        };
        lane.from.add(line.from);
        lane.to.add(line.to);
        lanes.set(keyOf(line), lane);
    }

    // The shortest is next to the nodes; one that overlaps it goes around.
    const span = (lane: Lane) => {
        const ys = [...lane.from, ...lane.to].map(middle);

        return { top: Math.min(...ys), bottom: Math.max(...ys) };
    };
    const length = (lane: Lane) => span(lane).bottom - span(lane).top;
    const placed: Lane[] = [];

    for (const lane of [...lanes.values()].sort(
        (a, b) => length(a) - length(b),
    )) {
        const { top, bottom } = span(lane);
        const taken = placed
            .filter((o) => span(o).top <= bottom && top <= span(o).bottom)
            .map((o) => o.at);
        lane.at = Math.min(LANES - 1, Math.max(-1, ...taken) + 1);
        placed.push(lane);
    }

    // Where a lane meets a node that has several: apart, and without crossing.
    const stub = (id: string, lane: Lane, side: 'from' | 'to') => {
        const here = placed
            .filter((o) => o[side].has(id))
            .sort((a, b) => (side === 'from' ? b.at - a.at : a.at - b.at));

        return (
            middle(id) + (here.indexOf(lane) - (here.length - 1) / 2) * STUB_GAP
        );
    };

    return new Map(
        drawn.flatMap((line) => {
            const lane = lanes.get(keyOf(line));
            const right = boxes.get(line.from)?.x;

            if (!lane || right === undefined) {
                return [];
            }

            const x = right - LANE_FIRST - lane.at * LANE_GAP;
            const y1 = stub(line.from, lane, 'from');
            const y2 = stub(line.to, lane, 'to');
            const r = y2 > y1 ? CORNER : -CORNER;

            return [
                [
                    line.key,
                    `M${right} ${y1}H${x + CORNER}Q${x} ${y1} ${x} ${y1 + r}V${y2 - r}Q${x} ${y2} ${x + CORNER} ${y2}H${right}`,
                ],
            ];
        }),
    );
}

function bezier({ p0, p1, p2, p3 }: Curve, t: number): Pt {
    const u = 1 - t;
    const a = u * u * u;
    const b = 3 * u * u * t;
    const c = 3 * u * t * t;
    const d = t * t * t;

    return {
        x: a * p0.x + b * p1.x + c * p2.x + d * p3.x,
        y: a * p0.y + b * p1.y + c * p2.y + d * p3.y,
    };
}

function overlaps(a: Box, b: Box, pad: number): boolean {
    return (
        a.x < b.x + b.w + pad &&
        b.x < a.x + a.w + pad &&
        a.y < b.y + b.h + pad &&
        b.y < a.y + a.h + pad
    );
}

export type Placed<L> = { line: L; box: Box; text: string };

/**
 * Where the labels sit: on their line, from its middle outwards until one
 * overlaps no node and no other label. A line gets the first of its texts
 * that fits, or none. Stacked lines have no room for labels.
 */
export function placeLabels<
    L extends Link & { texts?: string[]; icon?: boolean },
>(lines: L[], { boxes, columns }: Layout): Placed<L>[] {
    const labels: Placed<L>[] = [];

    for (const line of columns ? lines : []) {
        const a = boxes.get(line.from);
        const b = boxes.get(line.to);

        if (!a || !b || !line.texts?.length) {
            continue;
        }

        const curve = curveBetween(a, b, true);
        const fits = (text: string) => {
            // Measured numbers are monospaced, a state is an icon and words.
            const w = Math.round(
                line.icon ? text.length * 6.3 + 34 : text.length * 7.3 + 18,
            );

            for (const t of [0.5, 0.38, 0.62, 0.28, 0.72, 0.2, 0.8]) {
                const p = bezier(curve, t);
                const box = {
                    x: Math.round(p.x - w / 2),
                    y: Math.round(p.y - LABEL_H / 2),
                    w,
                    h: LABEL_H,
                };

                if (
                    ![...boxes.values()].some((node) =>
                        overlaps(box, node, 2),
                    ) &&
                    !labels.some((placed) => overlaps(box, placed.box, 4))
                ) {
                    labels.push({ line, box, text });

                    return true;
                }
            }

            return false;
        };

        line.texts.some(fits);
    }

    return labels;
}
