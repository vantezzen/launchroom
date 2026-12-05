import { useEffect } from 'react';
import { liveReload } from '@/lib/live-reload';

/** How often a node in its first deploy asks for its newest log line. */
const REFRESH_MS = 3_000;

/**
 * While a service deploys for the first time, its node shows the newest
 * log line (U30). Status changes arrive over the environment channel; log
 * lines don't, so the canvas reloads its nodes every few seconds until no
 * node is in a first deploy.
 */
export function useFirstDeployRefresh(
    nodes: App.Data.Canvas.CanvasNodeData[],
): void {
    const deploying = nodes.some((node) => node.firstDeploy);

    useEffect(() => {
        if (!deploying) {
            return;
        }

        const timer = window.setInterval(
            () => liveReload(['nodes']),
            REFRESH_MS,
        );

        return () => window.clearInterval(timer);
    }, [deploying]);
}
