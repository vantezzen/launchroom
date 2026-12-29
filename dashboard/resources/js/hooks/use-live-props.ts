import { useEffect } from 'react';
import { liveReload } from '@/lib/live-reload';

type VisibilitySource = Pick<
    Document,
    'visibilityState' | 'addEventListener' | 'removeEventListener'
>;

/**
 * Calls `tick` every `everyMs` while the tab is visible, and once right
 * away when it becomes visible again. Returns a stop function.
 */
export function schedulePoll(
    tick: () => void,
    everyMs: number,
    doc: VisibilitySource = document,
): () => void {
    const timer = window.setInterval(() => {
        if (doc.visibilityState === 'visible') {
            tick();
        }
    }, everyMs);
    const onVisibility = () => {
        if (doc.visibilityState === 'visible') {
            tick();
        }
    };

    doc.addEventListener('visibilitychange', onVisibility);

    return () => {
        window.clearInterval(timer);
        doc.removeEventListener('visibilitychange', onVisibility);
    };
}

/** A poll rests at least this many times as long as its last answer took. */
const REST = 8;

/** A request whose end never arrives holds the poll back this long. */
const STUCK_MS = 30_000;

/**
 * Slows a poll down on a busy server: no request while one is under way,
 * and a rest after each one that grows with the time it took. A reload that
 * takes 0.1 s keeps its interval; one that takes 1 s on a server with one
 * core busy building runs every 9 s, not every 3 (docs/10 §3, D188).
 */
export function paced(
    load: (done: VoidFunction) => void,
    now: () => number = () => performance.now(),
): VoidFunction {
    let notBefore = 0;

    return () => {
        const start = now();

        if (start < notBefore) {
            return;
        }

        notBefore = start + STUCK_MS;
        load(() => {
            const end = now();
            notBefore = end + (end - start) * REST;
        });
    };
}

/**
 * Keeps the page props `only` current while `while` holds, as background
 * reloads (`liveReload`, docs/10 §3) that never cancel the user's click.
 * For state that changes without a realtime event (a server joining, a
 * move or certificate in progress).
 */
export function useLiveProps(
    only: string[],
    { while: active = true, everyMs }: { while?: boolean; everyMs: number },
): void {
    const key = only.join(',');

    useEffect(() => {
        if (!active) {
            return;
        }

        return schedulePoll(
            paced((done) => liveReload(key.split(','), undefined, done)),
            everyMs,
        );
    }, [active, key, everyMs]);
}
