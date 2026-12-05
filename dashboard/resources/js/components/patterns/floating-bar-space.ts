import { useCallback, useEffect, useRef } from 'react';

/**
 * Room that floating bars take at the bottom of the viewport (U10): every
 * mounted bar registers here, and the tallest one's distance from the
 * viewport's bottom edge is published as `--floating-bar-space` on the root
 * element. The Toaster stacks toasts above it, so a toast never covers a
 * bar's Apply or Save.
 */
const bars = new Set<HTMLElement>();
let frame = 0;
let observer: ResizeObserver | null = null;

export const FLOATING_BAR_SPACE = '--floating-bar-space';

/** The space a set of bar rectangles needs: from the highest top edge down to the viewport's bottom. */
export function spaceFor(tops: number[], viewportHeight: number): number {
    const visible = tops.filter((top) => top < viewportHeight);

    if (visible.length === 0) {
        return 0;
    }

    return Math.max(0, Math.round(viewportHeight - Math.min(...visible)));
}

function publish() {
    frame = 0;
    const tops = [...bars]
        .filter((bar) => bar.isConnected)
        .map((bar) => bar.getBoundingClientRect())
        .filter((rect) => rect.height > 0)
        .map((rect) => rect.top);

    document.documentElement.style.setProperty(
        FLOATING_BAR_SPACE,
        `${spaceFor(tops, window.innerHeight)}px`,
    );
}

function schedule() {
    if (frame === 0) {
        frame = window.requestAnimationFrame(publish);
    }
}

function listen() {
    observer = new ResizeObserver(schedule);
    window.addEventListener('resize', schedule);
    // Capture: bars inside scrolling panels move with their container.
    window.addEventListener('scroll', schedule, true);
}

function stopListening() {
    observer?.disconnect();
    observer = null;
    window.removeEventListener('resize', schedule);
    window.removeEventListener('scroll', schedule, true);
}

function register(element: HTMLElement): () => void {
    if (typeof ResizeObserver === 'undefined') {
        return () => undefined;
    }

    if (bars.size === 0) {
        listen();
    }

    bars.add(element);
    observer?.observe(element);
    schedule();

    return () => {
        bars.delete(element);
        observer?.unobserve(element);

        if (bars.size === 0) {
            stopListening();
        }

        schedule();
    };
}

/**
 * A callback ref for a floating bar's element: registers it while it is
 * in the document (portalled bars appear after their outlet does).
 */
export function useFloatingBarSpace(): (element: HTMLElement | null) => void {
    const release = useRef<(() => void) | null>(null);

    useEffect(() => () => release.current?.(), []);

    return useCallback((element: HTMLElement | null) => {
        release.current?.();
        release.current = element ? register(element) : null;
    }, []);
}
