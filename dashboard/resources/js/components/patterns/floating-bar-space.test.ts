import { describe, expect, it } from 'vite-plus/test';
import { spaceFor } from './floating-bar-space';

describe('floating bar space (U10)', () => {
    it('is nothing without a bar', () => {
        expect(spaceFor([], 900)).toBe(0);
    });

    it('reaches from the highest bar down to the viewport edge', () => {
        // A staged bar 64 px tall, 20 px above the bottom: toasts go above 84 px.
        expect(spaceFor([816], 900)).toBe(84);
        // A panel's bar and a page bar: the taller stack wins.
        expect(spaceFor([816, 790.4], 900)).toBe(110);
    });

    it('ignores bars scrolled out of view below the viewport', () => {
        expect(spaceFor([1200], 900)).toBe(0);
    });
});
