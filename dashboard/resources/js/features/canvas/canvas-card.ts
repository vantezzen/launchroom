import { useLayoutEffect, useSyncExternalStore } from 'react';

/** Width of the card at the canvas's top right with its gap (moment-card.tsx: w-[380px], right-4). */
export const CANVAS_CARD_WIDTH = 380 + 16;

let open = 0;
const listeners = new Set<() => void>();

function change(by: number) {
    open += by;
    listeners.forEach((listener) => listener());
}

/** Says that a card covers the canvas's top right while mounted. */
export function useCoversCanvas(covers: boolean) {
    useLayoutEffect(() => {
        if (!covers) {
            return;
        }

        change(1);

        return () => change(-1);
    }, [covers]);
}

/** Whether such a card is open: the view leaves room for it. */
export function useCanvasCardOpen(): boolean {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => open > 0,
        () => false,
    );
}
