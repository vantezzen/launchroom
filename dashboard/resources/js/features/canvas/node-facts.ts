import { secondarySignals } from '@/features/service-panel/panel-signals';
import { index as securityRoute } from '@/routes/security';
import { show as findingRoute } from '@/routes/security/findings';

/**
 * What a canvas node says beyond its status (U22, U30, D120): security
 * updates, broken references and a first deploy's progress, in words the
 * node, the phone list and the gallery share.
 */
type CanvasNode = App.Data.Canvas.CanvasNodeData;

/** Where "5 security updates" leads (docs/22 §9.1): the finding, or the Security page for this service. */
export function securityUpdatesHref(node: CanvasNode): string {
    return node.securityFinding
        ? findingRoute(node.securityFinding).url
        : securityRoute({ query: { service: node.id } }).url;
}

/** The security updates of a node as the panel's `actionNeeded` (one chip, one name). */
export function securityUpdates(
    node: CanvasNode,
): { count: number; href: string } | null {
    return node.securityUpdates > 0
        ? { count: node.securityUpdates, href: securityUpdatesHref(node) }
        : null;
}

/**
 * The one attention chip of a node (design-system §13.4 "one state has one
 * indicator"): open alerts the status or the backup line don't already
 * say, with open findings as "5 security updates". Surfaces without the
 * backup line (the phone list) keep the backup alert.
 */
export function nodeSignals(
    node: CanvasNode,
    { backupLine = true }: { backupLine?: boolean } = {},
) {
    const alerts =
        backupLine && node.backup?.status === 'failing'
            ? node.openAlerts.filter((alert) => alert.rule !== 'backup_failed')
            : node.openAlerts;

    return secondarySignals(node.status.reason, alerts, securityUpdates(node));
}

/** "1 broken reference", "3 broken references". */
export function brokenReferencesLabel(count: number): string {
    return count === 1 ? '1 broken reference' : `${count} broken references`;
}

/**
 * A first deploy's progress: the step that runs (or the next one), how many
 * steps are done, and the bar's segments.
 */
export function firstDeployProgress(deploy: App.Data.Canvas.FirstDeployData): {
    current: App.Data.Instance.FirstAppStepData | null;
    done: number;
    total: number;
} {
    const done = deploy.steps.filter(
        (step) => step.status === 'succeeded' || step.status === 'skipped',
    ).length;
    const current =
        deploy.steps.find(
            (step) => step.status === 'running' || step.status === 'failed',
        ) ??
        deploy.steps.find((step) => step.status === 'pending') ??
        null;

    return { current, done, total: deploy.steps.length };
}
