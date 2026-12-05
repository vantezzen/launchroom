import { useQuery } from '@tanstack/react-query';
import { ArrowDown } from 'lucide-react';
import { StatusIcon } from '@/components/status';
import { ChangeRow } from '@/features/staged-changes/staged-changes-sheet';
import { relativeTime, shortSha } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { rollbackPreview } from '@/routes/deployments';
import { firstLine } from './format';

/** What a rollback row shows of a deployment (a summary or a ref). */
export type RollbackSide = {
    commitSha: string | null;
    commitMessage: string | null;
    queuedAt: string;
};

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
                <span className="truncate">
                    {firstLine(side.commitMessage) ?? 'No commit message'}
                </span>
                <span className="ml-auto shrink-0 pl-2 text-muted-foreground">
                    {relativeTime(side.queuedAt)}
                </span>
            </span>
        </div>
    );
}

/** Code and settings go back; data stays (D118, R1#20). */
export const ROLLBACK_CONSEQUENCE =
    'Code and settings go back, without a rebuild. Database contents and volumes stay as they are.';

type Item = App.Data.Specs.ChangeItem;

/**
 * Rollback confirm body (DPL-8, flows §7): what serves now, then what
 * traffic goes back to, so the choice is visible and not only described.
 * With `deployment` (the target's route ids) it lists what changes in the
 * service's settings, like staged changes (D118): which variables go away.
 */
export function RollbackRows({
    current,
    target,
    deployment,
    items: given,
}: {
    current: RollbackSide | null;
    target: RollbackSide;
    deployment?: { project: string; environment: string; deployment: string };
    /** The changes, when the caller has them (the design gallery). */
    items?: Item[];
}) {
    const { data } = useQuery({
        queryKey: ['rollback-preview', deployment?.deployment],
        queryFn: ({ signal }) =>
            requestJson<{ items: Item[] }>(
                'get',
                rollbackPreview(deployment!).url,
                undefined,
                signal,
            ),
        enabled: deployment !== undefined && given === undefined,
        staleTime: 30_000,
    });
    const items = given ?? data?.items ?? null;

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-1.5 rounded-lg border bg-recessed px-3 py-2.5">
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
            {items !== null && items.length > 0 && (
                <div className="flex flex-col gap-1">
                    <p className="type-small text-muted-foreground">
                        Settings that change
                    </p>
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
            )}
            {items !== null && items.length === 0 && deployment && (
                <p className="type-small text-muted-foreground">
                    Same settings as now: only the code goes back.
                </p>
            )}
        </div>
    );
}
