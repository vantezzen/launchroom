import { useLiveProps } from '@/hooks/use-live-props';

/** How often a node in its first deploy asks for its newest log line. */
const REFRESH_MS = 3_000;

/**
 * While a service deploys for the first time, its node shows the newest
 * log line (U30). Status changes arrive over the environment channel; log
 * lines don't, so the canvas reloads its nodes every few seconds until no
 * node is in a first deploy. The first deployment's card (D185) reads the
 * same line, and what follows it.
 */
export function useFirstDeployRefresh(
    nodes: App.Data.Canvas.CanvasNodeData[],
    firstDeployment: App.Data.LiveMoment.FirstDeploymentData | null = null,
): void {
    const deploying =
        nodes.some((node) => node.firstDeploy) ||
        firstDeployment?.state === 'deploying';

    useLiveProps(['nodes', 'firstDeployment', 'liveMoment'], {
        while: deploying,
        everyMs: REFRESH_MS,
    });
}
