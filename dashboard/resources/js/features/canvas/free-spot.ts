import type { Node } from '@xyflow/react';
import { NODE_HEIGHT, NODE_WIDTH } from './auto-layout';

type XY = { x: number; y: number };
type Placed = Pick<Node, 'type' | 'position' | 'measured'>;

const GAP = 48;
const RINGS = 6;

/**
 * Where a new volume goes: right of its service, or the next spot below that
 * covers no other card (a database often sits there already).
 */
export function volumeSpot(
    owner: XY,
    volume: { width: number; height: number },
    cards: { position: XY; width: number; height: number }[],
): XY {
    const x = owner.x + NODE_WIDTH + 96;
    const step = volume.height + 20;

    for (let row = 0; row < 40; row++) {
        const y = owner.y + row * step;
        const covered = cards.some(
            (card) =>
                x < card.position.x + card.width &&
                x + volume.width > card.position.x &&
                y < card.position.y + card.height &&
                y + volume.height > card.position.y,
        );

        if (!covered) {
            return { x, y };
        }
    }

    return { x, y: owner.y };
}

/**
 * Where a new card goes: centred on a point, or at the nearest place around
 * it that covers no other card.
 */
export function freeSpot(center: XY, nodes: Placed[]): XY {
    const cards = nodes.filter((node) => node.type !== 'group-frame');
    const start = {
        x: Math.round(center.x - NODE_WIDTH / 2),
        y: Math.round(center.y - NODE_HEIGHT / 2),
    };
    const spots: XY[] = [];

    for (let column = -RINGS; column <= RINGS; column++) {
        for (let row = -RINGS; row <= RINGS; row++) {
            spots.push({
                x: start.x + column * (NODE_WIDTH + GAP),
                y: start.y + row * (NODE_HEIGHT + GAP),
            });
        }
    }

    const distance = (spot: XY) =>
        Math.hypot(spot.x - start.x, spot.y - start.y);
    const free = (spot: XY) =>
        cards.every(({ position, measured }) => {
            const width = measured?.width ?? NODE_WIDTH;
            const height = measured?.height ?? NODE_HEIGHT;

            return (
                spot.x >= position.x + width + GAP / 2 ||
                spot.x + NODE_WIDTH + GAP / 2 <= position.x ||
                spot.y >= position.y + height + GAP / 2 ||
                spot.y + NODE_HEIGHT + GAP / 2 <= position.y
            );
        });

    return spots.sort((a, b) => distance(a) - distance(b)).find(free) ?? start;
}
