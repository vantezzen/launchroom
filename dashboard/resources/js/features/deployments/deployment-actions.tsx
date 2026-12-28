import { router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { promoteDeployment } from '@/routes/environments';
import {
    cancel,
    redeploy,
    rollback,
    show,
    service as serviceDeployments,
} from '@/routes/deployments';
import { redeploy as redeployService } from '@/routes/deployments/service';
import { RedeployRows } from './redeploy-rows';
import {
    ROLLBACK_CONSEQUENCE,
    RollbackRows,
    rollbackTitle,
} from './rollback-rows';
import type { RollbackSide } from './rollback-rows';
import { LIFECYCLE_CONSEQUENCE } from '@/features/service-lifecycle/lifecycle';
import {
    optimisticQueued,
    rollbackToast,
} from '@/features/service-lifecycle/optimistic';

type Summary = App.Data.Deployments.DeploymentSummaryData;

export function deploymentUrl(deployment: Summary): string {
    return show({
        project: deployment.projectId,
        environment: deployment.environmentId,
        deployment: deployment.id,
    }).url;
}

export function deploymentArgs(deployment: Summary) {
    return {
        project: deployment.projectId,
        environment: deployment.environmentId,
        deployment: deployment.id,
    };
}

export function serviceDeploymentsUrl(
    project: string,
    environment: string,
    service: string,
): string {
    return serviceDeployments({ project, environment, service }).url;
}

export type PendingAction =
    | {
          kind: 'rollback';
          deployment: Summary;
          /** What serves now, shown above the target (DPL-8). */
          current?: RollbackSide | null;
      }
    | {
          kind: 'redeploy';
          deployment: Summary;
          /** Build the commit again without cache (D132). */
          noCache?: boolean;
      }
    | {
          kind: 'redeploy-service';
          project: string;
          environment: string;
          service: string;
          name: string;
      }
    | { kind: 'cancel'; deployment: Summary }
    | { kind: 'promote'; deployment: Summary };

function describe(action: PendingAction): {
    title: string;
    body?: ReactNode;
    description: ReactNode;
    confirm: string;
    destructive?: boolean;
} {
    switch (action.kind) {
        case 'rollback':
            return {
                title: rollbackTitle(action.deployment),
                body: (
                    <RollbackRows
                        current={action.current ?? null}
                        target={action.deployment}
                        deployment={deploymentArgs(action.deployment)}
                    />
                ),
                description: ROLLBACK_CONSEQUENCE,
                confirm: 'Roll back',
            };
        case 'redeploy':
            if (action.noCache) {
                return {
                    title: `Rebuild ${action.deployment.serviceName} without cache?`,
                    description:
                        'Builds the same commit again from scratch, without cached layers or packages, then deploys it. Slower than a redeploy. Use it when a build seems to use something stale. Staged changes stay staged.',
                    confirm: 'Rebuild without cache',
                };
            }

            return {
                title: `Redeploy ${action.deployment.serviceName}?`,
                body: (
                    <RedeployRows
                        project={action.deployment.projectId}
                        environment={action.deployment.environmentId}
                        service={action.deployment.serviceId}
                    />
                ),
                description: `${action.deployment.commitSha === null ? 'Deploys the service again' : 'Deploys the same commit again'} with the settings applied last. Staged changes stay staged.`,
                confirm: 'Redeploy',
            };
        case 'redeploy-service':
            return {
                title: `Redeploy ${action.name}?`,
                body: (
                    <RedeployRows
                        project={action.project}
                        environment={action.environment}
                        service={action.service}
                    />
                ),
                description: LIFECYCLE_CONSEQUENCE.redeploy,
                confirm: 'Redeploy',
            };
        case 'cancel':
            return {
                title: 'Cancel this deployment?',
                description:
                    action.deployment.status === 'ready'
                        ? 'The staged version stops and the current version keeps serving.'
                        : 'The build stops and the current version keeps serving.',
                confirm: 'Cancel deployment',
                destructive: true,
            };
        case 'promote':
            return {
                title: `Promote ${action.deployment.serviceName}?`,
                description:
                    'Traffic switches to the staged version, which is already running and healthy. Nothing is rebuilt or restarted, and the current version drains.',
                confirm: 'Promote',
            };
    }
}

/** A deployment built from a repository: it has a build cache to skip (D132). */
export function canRebuildWithoutCache(deployment: Summary): boolean {
    return deployment.commitSha !== null;
}

const FAILED: Record<PendingAction['kind'], string> = {
    rollback: 'Couldn’t roll back.',
    redeploy: 'Couldn’t redeploy.',
    'redeploy-service': 'Couldn’t redeploy.',
    cancel: 'Couldn’t cancel the deployment.',
    promote: 'Couldn’t promote the deployment.',
};

/**
 * Optimistic (docs/10 §3): the dialog closes on the click and the service's
 * node says "Queued" for a new deployment; the answer opens its page. A
 * failure puts the node back with a toast.
 */
function submit(action: PendingAction) {
    const options = {
        preserveScroll: true,
        ...rollbackToast(FAILED[action.kind]),
        ...(action.kind === 'redeploy-service'
            ? { optimistic: optimisticQueued(action.service) }
            : action.kind === 'rollback' || action.kind === 'redeploy'
              ? { optimistic: optimisticQueued(action.deployment.serviceId) }
              : {}),
    };

    if (action.kind === 'promote') {
        router.post(
            promoteDeployment(deploymentArgs(action.deployment)).url,
            {},
            options,
        );

        return;
    }

    switch (action.kind) {
        case 'rollback':
            router.post(
                rollback(deploymentArgs(action.deployment)).url,
                {},
                options,
            );
            break;
        case 'redeploy':
            router.post(
                redeploy(deploymentArgs(action.deployment)).url,
                action.noCache ? { noCache: true } : {},
                options,
            );
            break;
        case 'redeploy-service':
            router.post(
                redeployService({
                    project: action.project,
                    environment: action.environment,
                    service: action.service,
                }).url,
                {},
                options,
            );
            break;
        case 'cancel':
            router.post(
                cancel(deploymentArgs(action.deployment)).url,
                {},
                options,
            );
            break;
    }
}

/**
 * Confirmation for redeploy, rollback and cancel. Each action is an Inertia
 * visit; redeploy and rollback land on the new deployment's page.
 */
export function DeploymentActionDialog({
    action,
    onClose,
}: {
    action: PendingAction | null;
    onClose: () => void;
}) {
    const text = action ? describe(action) : null;

    return (
        <Dialog
            open={action !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            {/* A long name or message wraps instead of widening the dialog. */}
            <DialogContent className="[&>*]:min-w-0">
                {text && action && (
                    <>
                        <DialogTitle className="[overflow-wrap:anywhere]">
                            {text.title}
                        </DialogTitle>
                        {text.body}
                        <DialogDescription>
                            {text.description}
                        </DialogDescription>
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="secondary" type="button">
                                    Keep as is
                                </Button>
                            </DialogClose>
                            <Button
                                type="button"
                                variant={
                                    text.destructive ? 'destructive' : 'default'
                                }
                                onClick={() => {
                                    submit(action);
                                    onClose();
                                }}
                            >
                                {text.confirm}
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
