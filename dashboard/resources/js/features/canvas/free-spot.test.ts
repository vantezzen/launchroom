import { expect, test } from 'vite-plus/test';
import { NODE_HEIGHT, NODE_WIDTH } from './auto-layout';
import { freeSpot } from './free-spot';

const card = (x: number, y: number, type = 'service') => ({
    type,
    position: { x, y },
    measured: { width: NODE_WIDTH, height: NODE_HEIGHT },
});
const center = { x: NODE_WIDTH / 2, y: NODE_HEIGHT / 2 };

test('a new card sits in the middle when nothing is there', () => {
    expect(freeSpot(center, [])).toEqual({ x: 0, y: 0 });
    expect(freeSpot(center, [card(0, 0, 'group-frame')])).toEqual({
        x: 0,
        y: 0,
    });
});

test('a new card covers no other card, on either side', () => {
    const cards = [card(-40, 10), card(300, 0), card(-320, 0)];
    const spot = freeSpot(center, cards);

    for (const { position } of cards) {
        expect(
            Math.abs(spot.x - position.x) >= NODE_WIDTH ||
                Math.abs(spot.y - position.y) >= NODE_HEIGHT,
        ).toBe(true);
    }
});
