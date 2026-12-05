import { useEffect } from 'react';
import type { RefObject } from 'react';
import { revealSetting } from '@/components/settings/settings-shell';
import { focusAnchors, focusParam, withoutFocus } from './focus-setting';

/**
 * Brings the row named by `?focus=` into view and focuses its control once
 * the page under `root` shows it (pages mount lazily, so it retries for a
 * moment), then drops `focus` from the URL so Back and reloads don't jump
 * again. `key` re-runs it when the shown page changes.
 */
export function useFocusSetting(
    root: RefObject<HTMLElement | null>,
    key: string,
    /** The element to search in, below `root` (the open settings page). */
    scope?: string,
): void {
    useEffect(() => {
        const anchors = focusAnchors(focusParam(window.location.search));

        if (anchors.length === 0) {
            return;
        }

        let attempts = 0;
        let timer = 0;
        const done = () => {
            const url = `${window.location.pathname}${withoutFocus(window.location.search)}${window.location.hash}`;
            window.history.replaceState(window.history.state, '', url);
        };
        const run = () => {
            const page =
                (scope ? root.current?.querySelector(scope) : null) ??
                root.current;

            if (page && revealSetting(page, anchors)) {
                done();
            } else if (attempts++ < 20) {
                timer = window.setTimeout(run, 80);
            } else {
                done();
            }
        };
        timer = window.setTimeout(run, 60);

        return () => window.clearTimeout(timer);
    }, [root, key, scope]);
}
