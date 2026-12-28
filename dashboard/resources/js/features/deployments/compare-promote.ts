import { show as promote } from '@/routes/promotions';

/** Compare & promote with this environment as the source; the page picks production as the target. */
export function comparePromoteHref(
    deployment: App.Data.Deployments.DeploymentSummaryData,
): string {
    return promote(deployment.projectId, {
        query: { from: deployment.environmentId },
    }).url;
}
