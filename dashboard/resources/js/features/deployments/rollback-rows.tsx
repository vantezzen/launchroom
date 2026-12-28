import { useQuery } from '@tanstack/react-query';
import { ArrowDown, TriangleAlert } from 'lucide-react';
import { StatusIcon } from '@/components/status';
import { ChangeRow } from '@/features/staged-changes/staged-changes-sheet';
import { relativeTime, shortSha } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { rollbackPreview } from '@/routes/deployments';
import { deploymentTitle } from './format';

type Summary = App.Data.Deployments.DeploymentSummaryData;
type Preview = App.Data.Deployments.RollbackPreviewData;

/** What a rollback row shows of a deployment (a summary or a ref). */
export type RollbackSide = Pick<
    Summary,
    'commitSha' | 'commitMessage' | 'queuedAt' | 'title' | 'trigger'
>;

/** "Roll back web to 3b7d5e1?"; an image service has no commit to name, its row says what it was. */
export function rollbackTitle(
    deployment: Pick<Summary, 'serviceName' | 'commitSha'>,
): string {
    const sha = shortSha(deployment.commitSha);

    return sha
        ? `Roll back ${deployment.serviceName} to ${sha}?`
        : `Roll back ${deployment.serviceName}?`;
}

function Row({
    label,
    side,
    live,
}: {
    label: string;
    side: RollbackSide;
    live: boolean;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-0.5">
            <span className="type-small text-muted-foreground">{label}</span>
            <span className="flex min-w-0 items-center gap-1.5 type-small">
                <StatusIcon
                    state={live ? 'active' : 'idle'}
                    className="size-3 shrink-0"
                />
                {side.commitSha && (
                    <span className="shrink-0 type-mono-small">
                        {shortSha(side.commitSha)}
                    </span>
                )}
                <span className="truncate">{deploymentTitle(side)}</span>
                <span className="ml-auto shrink-0 pl-2 text-muted-foreground">
                    {relativeTime(side.queuedAt)}
                </span>
            </span>
        </div>
    );
}

/** True for every rollback; what changes is in the rows (D118, R1#20). */
export const ROLLBACK_CONSEQUENCE =
    'Nothing is built again. Database contents and volumes stay as they are.';

/** "STRIPE_KEY goes back to its earlier value. …": a revoked key comes back too. */
export function secretsWarning(keys: string[]): string | null {
    if (keys.length === 0) {
        return null;
    }

    if (keys.length === 1) {
        return `${keys[0]} goes back to its earlier value. If you revoked that one, the app can’t use it.`;
    }

    return `${keys.slice(0, -1).join(', ')} and ${keys.at(-1)} go back to their earlier values. If you revoked those, the app can’t use them.`;
}

/** Changed settings of the service, worded like staged changes; values of variables never show. */
export function SettingRows({
    title,
    items,
}: {
    title: string;
    items: App.Data.Specs.ChangeItem[];
}) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <p className="type-small text-muted-foreground">{title}</p>
            <ul className="flex max-h-48 flex-col overflow-y-auto">
                {items.map((item) => (
                    <ChangeRow
                        key={item.path}
                        item={item}
                        prefix={item.label.replace(/: .*$/, ': ')}
                    />
                ))}
            </ul>
        </div>
    );
}

/**
 * Rollback confirm body (DPL-8, flows §7): what serves now, then what
 * traffic goes back to, so the choice is visible and not only described.
 * With `deployment` (the target's route ids) it lists what changes in the
 * service's settings, like staged changes (D118), which secrets go back to
 * an earlier value and whether pushes wait afterwards (D176).
 */
export function RollbackRows({
    current,
    target,
    deployment,
    preview: given,
}: {
    current: RollbackSide | null;
    target: RollbackSide;
    deployment?: { project: string; environment: string; deployment: string };
    /** The changes, when the caller has them (the design gallery). */
    preview?: Preview;
}) {
    const { data } = useQuery({
        queryKey: ['rollback-preview', deployment?.deployment],
        queryFn: ({ signal }) =>
            requestJson<Preview>(
                'get',
                rollbackPreview(deployment!).url,
                undefined,
                signal,
            ),
        enabled: deployment !== undefined && given === undefined,
        staleTime: 30_000,
    });
    const preview = given ?? data ?? null;
    const warning = preview ? secretsWarning(preview.secrets) : null;

    return (
        <div className="flex min-w-0 flex-col gap-3">
            <div className="flex min-w-0 flex-col gap-1.5 rounded-lg border bg-recessed px-3 py-2.5">
                {current && (
                    <>
                        <Row label="Now live" side={current} live />
                        <ArrowDown
                            aria-hidden="true"
                            className="size-3.5 text-muted-foreground"
                        />
                    </>
                )}
                <Row label="Roll back to" side={target} live={false} />
            </div>
            {preview &&
                (preview.items.length > 0 ? (
                    <SettingRows
                        title="Settings that change"
                        items={preview.items}
                    />
                ) : (
                    <p className="type-small text-muted-foreground">
                        The settings are the same as now.
                    </p>
                ))}
            {warning && (
                <p className="flex min-w-0 items-start gap-2 type-small">
                    <TriangleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0 text-status-progress"
                    />
                    <span className="min-w-0 [overflow-wrap:anywhere]">
                        {warning}
                    </span>
                </p>
            )}
            {preview?.pausesAutoDeploy && (
                <p className="type-small text-muted-foreground">
                    New pushes wait until you resume auto-deploy.
                </p>
            )}
        </div>
    );
}
