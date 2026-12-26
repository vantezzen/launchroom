import { useEffect, useState } from 'react';

/** How long a node shows the drawn check after it went live. */
export const GO_LIVE_HOLD_MS = 4_000;

/**
 * True for a few seconds after a node's status turned from progress to
 * active while it was on screen (D166, design-system §8): the new version
 * took over. Opening a canvas where it is already live shows nothing.
 */
export function useGoLive(state: App.Enums.StatusTone): boolean {
    const [previous, setPrevious] = useState(state);
    const [liveAt, setLiveAt] = useState<number | null>(null);

    if (previous !== state) {
        setPrevious(state);
        setLiveAt(
            previous === 'progress' && state === 'active' ? Date.now() : null,
        );
    }

    useEffect(() => {
        if (liveAt === null) {
            return;
        }

        const timer = window.setTimeout(() => setLiveAt(null), GO_LIVE_HOLD_MS);

        return () => window.clearTimeout(timer);
    }, [liveAt]);

    return liveAt !== null;
}
