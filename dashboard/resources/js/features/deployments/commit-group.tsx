import { Link } from '@inertiajs/react';
import { GitCommitHorizontal, MoreHorizontal, Undo2 } from 'lucide-react';
import { CommitAvatar } from '@/components/commit-avatar';
import { Duration } from '@/components/elapsed';
import { Logo } from '@/components/logo';
import { TimeAgo } from '@/components/time-ago';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { PendingAction } from '@/features/deployments/deployment-actions';
import {
    canRebuildWithoutCache,
    deploymentUrl,
} from '@/features/deployments/deployment-actions';
import {
    deploymentSeconds,
    deploymentTitle,
    isInProgress,
    startedBy,
} from '@/features/deployments/format';
import { useNow } from '@/hooks/use-now';
import { cn } from '@/lib/utils';
import { shortSha } from '@/lib/format';
import { comparePromoteHref } from './compare-promote';
import { DeploymentStatus } from './deployment-status';

type Summary = App.Data.Deployments.DeploymentSummaryData;

export type CommitGroup = {
    key: string;
    deployments: Summary[];
};

/**
 * Consecutive deployments of one commit (or one config deploy) in one
 * environment form a group: "3b7d5e1 fix: order totals → api ✓, web ✓".
 */
export function groupByCommit(deployments: Summary[]): CommitGroup[] {
    const groups: CommitGroup[] = [];

    for (const deployment of deployments) {
        const key = `${deployment.commitSha ?? deployment.trigger}|${deployment.environmentId}|${deployment.trigger}`;
        const last = groups.at(-1);
        const head = last?.deployments[0];

        if (
            last &&
            head &&
            last.key === key &&
            Math.abs(
                Date.parse(head.queuedAt) - Date.parse(deployment.queuedAt),
            ) <
                15 * 60_000 &&
            !last.deployments.some(
                (item) => item.serviceId === deployment.serviceId,
            )
        ) {
            last.deployments.push(deployment);
        } else {
            groups.push({ key, deployments: [deployment] });
        }
    }

    return groups;
}

/**
 * The duration of one row. A running deployment ticks on
 * the page's shared clock; only this cell re-renders.
 */
function RowTiming({ deployment }: { deployment: Summary }) {
    const running =
        deployment.durationSeconds === null &&
        deployment.startedAt !== null &&
        deployment.finishedAt === null;
    const now = useNow(running);
    const seconds = deploymentSeconds(deployment, now);

    return (
        <>
            <span
                className={cn(
                    'w-14 shrink-0 text-right type-small tabular-nums',
                    isInProgress(deployment.status)
                        ? 'text-foreground'
                        : 'text-muted-foreground',
                )}
            >
                <Duration seconds={seconds} />
            </span>
        </>
    );
}

/**
 * "Roll back" in the open on the version that was live before the current
 * one (D118): the usual way back, one click away instead of in `⋯`.
 */
function RollbackButton({
    deployment,
    onAction,
}: {
    deployment: Summary;
    onAction: (action: PendingAction) => void;
}) {
    return (
        <Button
            variant="outline"
            size="sm"
            className="relative z-10 shrink-0 max-sm:hidden"
            onClick={() => onAction({ kind: 'rollback', deployment })}
        >
            <Undo2 aria-hidden="true" />
            Roll back
        </Button>
    );
}

function RowActions({
    deployment,
    onAction,
}: {
    deployment: Summary;
    onAction: (action: PendingAction) => void;
}) {
    const running =
        isInProgress(deployment.status) && deployment.status !== 'ready';

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    className="relative z-10 shrink-0 text-muted-foreground"
                    aria-label={`Actions for ${deployment.serviceName} ${shortSha(deployment.commitSha) ?? deployment.id}`}
                >
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem asChild>
                    <Link href={deploymentUrl(deployment)}>
                        Open deployment
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                {deployment.canCompare && (
                    <DropdownMenuItem asChild>
                        <Link href={comparePromoteHref(deployment)}>
                            Compare & promote
                        </Link>
                    </DropdownMenuItem>
                )}
                {deployment.status === 'ready' && (
                    <DropdownMenuItem
                        onSelect={() =>
                            onAction({ kind: 'promote', deployment })
                        }
                    >
                        Promote
                    </DropdownMenuItem>
                )}
                {!running && (
                    <DropdownMenuItem
                        onSelect={() =>
                            onAction({ kind: 'redeploy', deployment })
                        }
                    >
                        {deployment.commitSha
                            ? 'Redeploy this commit'
                            : 'Redeploy'}
                    </DropdownMenuItem>
                )}
                {!running && canRebuildWithoutCache(deployment) && (
                    <DropdownMenuItem
                        onSelect={() =>
                            onAction({
                                kind: 'redeploy',
                                deployment,
                                noCache: true,
                            })
                        }
                    >
                        Rebuild without cache
                    </DropdownMenuItem>
                )}
                {deployment.canRollback && (
                    <DropdownMenuItem
                        onSelect={() =>
                            onAction({ kind: 'rollback', deployment })
                        }
                    >
                        Roll back to this
                    </DropdownMenuItem>
                )}
                {(running || deployment.status === 'ready') && (
                    <DropdownMenuItem
                        onSelect={() =>
                            onAction({ kind: 'cancel', deployment })
                        }
                    >
                        Cancel deployment
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * One commit's deployments as a calm card (direction §9.6): the commit on
 * top (message, sha, who, environment, age), then one row per service with
 * its status word, logo and name, the failure line and the duration. A
 * deployment of one service is a single row.
 */
export function CommitGroupCard({
    group,
    logos,
    showEnvironment,
    canDeploy,
    onAction,
    rollbackTargets = new Set<string>(),
}: {
    group: CommitGroup;
    logos: Map<string, string>;
    showEnvironment: boolean;
    canDeploy: boolean;
    onAction: (action: PendingAction) => void;
    /** The versions that were live before the current ones: Roll back shows on their rows. */
    rollbackTargets?: Set<string>;
}) {
    const head = group.deployments[0];

    // One service: one row, the service beside the title (D118).
    if (group.deployments.length === 1) {
        return (
            <SingleDeploymentRow
                deployment={head}
                logo={logos.get(head.serviceId) ?? 'app'}
                showEnvironment={showEnvironment}
                canDeploy={canDeploy}
                onAction={onAction}
                rollback={canDeploy && rollbackTargets.has(head.id)}
            />
        );
    }

    return (
        <li className="overflow-hidden rounded-[14px] border bg-card shadow-card">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 pt-3.5 pb-2.5">
                <span className="flex min-w-0 flex-1 items-center gap-2.5">
                    <CommitAvatar
                        name={head.commitAuthor ?? head.actorName}
                        avatarUrl={head.commitAuthorAvatarUrl}
                    />
                    <span className="flex min-w-0 flex-col">
                        <span className="truncate type-body font-medium">
                            {deploymentTitle(head)}
                        </span>
                        {head.note && (
                            <span className="truncate type-small text-muted-foreground">
                                {head.note}
                            </span>
                        )}
                    </span>
                </span>
                <span className="flex items-center gap-x-3 type-small text-muted-foreground">
                    {head.commitSha && (
                        <span className="inline-flex items-center gap-1 type-mono-small">
                            <GitCommitHorizontal
                                aria-hidden="true"
                                className="size-3.5"
                            />
                            {shortSha(head.commitSha)}
                        </span>
                    )}
                    <span>{startedBy(head)}</span>
                    {showEnvironment && <span>{head.environmentName}</span>}
                    <TimeAgo value={head.queuedAt} />
                </span>
            </div>
            <ul className="border-t">
                {group.deployments.map((deployment) => {
                    return (
                        <li
                            key={deployment.id}
                            className="group relative flex min-h-12 items-center gap-3 border-b px-4 py-2 transition-colors duration-fast last:border-b-0 hover:bg-(--hover)/50"
                        >
                            <span className="w-28 shrink-0 max-sm:w-auto">
                                <DeploymentStatus deployment={deployment} />
                            </span>
                            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                <Link
                                    href={deploymentUrl(deployment)}
                                    className="flex min-w-0 items-center gap-2 outline-none after:absolute after:inset-0 focus-visible:underline"
                                >
                                    <Logo
                                        kind={
                                            logos.get(deployment.serviceId) ??
                                            'app'
                                        }
                                        name={deployment.serviceName}
                                        size={20}
                                        decorative
                                    />
                                    <span className="truncate type-label">
                                        {deployment.serviceName}
                                    </span>
                                    {deployment.rollbackReason && (
                                        <Badge
                                            variant="outline"
                                            title={deployment.rollbackReason}
                                        >
                                            Rolled back automatically
                                        </Badge>
                                    )}
                                </Link>
                                {deployment.status === 'failed' &&
                                    deployment.failureSummary && (
                                        <span className="truncate pl-7 type-small text-muted-foreground">
                                            {deployment.failureSummary}
                                        </span>
                                    )}
                            </span>
                            {canDeploy &&
                                rollbackTargets.has(deployment.id) && (
                                    <RollbackButton
                                        deployment={deployment}
                                        onAction={onAction}
                                    />
                                )}
                            <RowTiming deployment={deployment} />
                            {canDeploy ? (
                                <RowActions
                                    deployment={deployment}
                                    onAction={onAction}
                                />
                            ) : (
                                <span
                                    className="size-8 shrink-0"
                                    aria-hidden="true"
                                />
                            )}
                        </li>
                    );
                })}
            </ul>
        </li>
    );
}

/**
 * A deployment of one service as a single row: status, the service's
 * logo, the title over who, sha and age, the duration and its actions.
 */
function SingleDeploymentRow({
    deployment,
    logo,
    showEnvironment,
    canDeploy,
    onAction,
    rollback,
}: {
    deployment: Summary;
    logo: string;
    showEnvironment: boolean;
    canDeploy: boolean;
    onAction: (action: PendingAction) => void;
    rollback: boolean;
}) {
    return (
        <li className="group relative flex min-h-14 items-center gap-3 overflow-hidden rounded-[14px] border bg-card px-4 py-3 shadow-card transition-colors duration-fast hover:bg-(--hover)/50">
            <span className="w-28 shrink-0 max-sm:hidden">
                <DeploymentStatus deployment={deployment} />
            </span>
            <Logo
                kind={logo}
                name={deployment.serviceName}
                size={20}
                decorative
            />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <Link
                    href={deploymentUrl(deployment)}
                    className="flex min-w-0 items-center gap-2 outline-none after:absolute after:inset-0 focus-visible:underline"
                >
                    <span className="truncate type-label">
                        {deployment.serviceName}
                    </span>
                    <span className="min-w-0 truncate type-body text-muted-foreground">
                        {deploymentTitle(deployment)}
                    </span>
                    {deployment.rollbackReason && (
                        <Badge
                            variant="outline"
                            title={deployment.rollbackReason}
                        >
                            Rolled back automatically
                        </Badge>
                    )}
                </Link>
                <span className="flex min-w-0 flex-wrap items-center gap-x-3 type-small text-muted-foreground">
                    <span className="sm:hidden">
                        <DeploymentStatus deployment={deployment} />
                    </span>
                    {deployment.commitSha && (
                        <span className="type-mono-small">
                            {shortSha(deployment.commitSha)}
                        </span>
                    )}
                    <span>{startedBy(deployment)}</span>
                    {showEnvironment && (
                        <span>{deployment.environmentName}</span>
                    )}
                    <TimeAgo value={deployment.queuedAt} />
                </span>
                {deployment.note && (
                    <span className="truncate type-small text-muted-foreground">
                        {deployment.note}
                    </span>
                )}
                {deployment.status === 'failed' &&
                    deployment.failureSummary && (
                        <span className="truncate type-small text-status-error">
                            {deployment.failureSummary}
                        </span>
                    )}
            </span>
            {rollback && (
                <RollbackButton deployment={deployment} onAction={onAction} />
            )}
            <RowTiming deployment={deployment} />
            {canDeploy ? (
                <RowActions deployment={deployment} onAction={onAction} />
            ) : (
                <span className="size-8 shrink-0" aria-hidden="true" />
            )}
        </li>
    );
}
