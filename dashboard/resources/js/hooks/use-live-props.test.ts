import {
    afterEach,
    beforeEach,
    describe,
    expect,
    test,
    vi,
} from 'vite-plus/test';
import { paced, schedulePoll } from './use-live-props';

class FakeDocument extends EventTarget {
    visibilityState: 'visible' | 'hidden' = 'visible';

    setVisibility(state: 'visible' | 'hidden') {
        this.visibilityState = state;
        this.dispatchEvent(new Event('visibilitychange'));
    }
}

let doc: FakeDocument;

beforeEach(() => {
    vi.useFakeTimers();
    doc = new FakeDocument();
    vi.stubGlobal('window', globalThis);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

describe('live props polling', () => {
    test('ticks on the interval while visible', () => {
        const tick = vi.fn();
        const stop = schedulePoll(tick, 4000, doc);

        vi.advanceTimersByTime(12_000);
        expect(tick).toHaveBeenCalledTimes(3);

        stop();
        vi.advanceTimersByTime(12_000);
        expect(tick).toHaveBeenCalledTimes(3);
    });

    test('pauses while hidden and catches up once when shown', () => {
        const tick = vi.fn();
        const stop = schedulePoll(tick, 4000, doc);

        doc.setVisibility('hidden');
        vi.advanceTimersByTime(20_000);
        expect(tick).not.toHaveBeenCalled();

        doc.setVisibility('visible');
        expect(tick).toHaveBeenCalledTimes(1);

        stop();
        doc.setVisibility('hidden');
        doc.setVisibility('visible');
        expect(tick).toHaveBeenCalledTimes(1);
    });
});

describe('paced polling', () => {
    /** Ticks every 3 s for a minute against a server that needs `takes` ms. */
    function requests(takes: number) {
        let now = 0;
        let sent = 0;
        const open: { at: number; done: VoidFunction }[] = [];
        const tick = paced(
            (done) => {
                expect(open).toHaveLength(0);
                sent++;
                open.push({ at: now + takes, done });
            },
            () => now,
        );

        for (; now <= 60_000; now += 100) {
            if (open[0] && open[0].at <= now) {
                open.pop()?.done();
            }

            if (now % 3000 === 0) {
                tick();
            }
        }

        return sent;
    }

    test('keeps the interval on a server that answers in time', () => {
        expect(requests(200)).toBe(21);
    });

    test('slows down on a busy server', () => {
        expect(requests(1000)).toBe(7);
        expect(requests(5000)).toBe(2);
    });

    test('goes on when an answer never arrives', () => {
        let now = 0;
        const load = vi.fn();
        const tick = paced(load, () => now);

        tick();
        now = 29_000;
        tick();
        expect(load).toHaveBeenCalledTimes(1);

        now = 30_000;
        tick();
        expect(load).toHaveBeenCalledTimes(2);
    });
});
