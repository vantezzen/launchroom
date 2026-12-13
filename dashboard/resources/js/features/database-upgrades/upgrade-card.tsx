import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowUpCircle, RotateCcw, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { ServiceActivityEvents } from '@/components/channel-events';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { TypedConfirmDialog } from '@/components/patterns/typed-confirm-dialog';
import { SettingsCard } from '@/components/settings/settings-card';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { CopySteps } from '@/features/data-transfer/copy-run';
import { RequestFailed, requestJson } from '@/lib/http';
import { formatEstimate } from '@/lib/format';
import {
    cancel as cancelRoute,
    keep as keepRoute,
    rollback as rollbackRoute,
    show as showRoute,
} from '@/routes/transfers/services/upgrade';
import { UpgradeSheet } from './upgrade-sheet';
import type { DatabaseUpgrade } from './upgrade-sheet';

type Run = App.Data.Databases.DatabaseUpgradeRunData;
type RunStatus = App.Enums.Databases.DatabaseUpgradeStatus;

const working: RunStatus[] = [
    'preparing',
    'holding',
    'copying',
    'switching',
    'rolling_back',
];

function heading(run: Run): string {
    switch (run.status) {
        case 'succeeded':
        case 'completed':
            return `Upgraded to ${run.to}`;
        case 'failed':
            return `The upgrade to ${run.to} didn’t finish`;
        case 'cancelled':
            return 'Upgrade cancelled';
        case 'rolling_back':
            return `Rolling back to ${run.from}`;
        case 'rolled_back':
            return `Rolled back to ${run.from}`;
        default:
            return `Upgrading to ${run.to}`;
    }
}

function tone(run: Run): StatusState {
    switch (run.status) {
        case 'succeeded':
        case 'completed':
        case 'rolled_back':
            return 'active';
        case 'failed':
            return 'failed';
        case 'cancelled':
            return 'idle';
        default:
            return 'progress';
    }
}

function day(value: string): string {
    return new Date(value).toLocaleDateString([], {
        month: 'short',
        day: 'numeric',
    });
}

function messageOf(error: unknown, fallback: string): string {
    return error instanceof RequestFailed || error instanceof Error
        ? error.message
        : fallback;
}

/**
 * Major version upgrades on a database's Source settings (D148, docs/14
 * §15): the version it runs and the newer one it can go to, the run with
 * its steps while it upgrades, and after the switch the way back until
 * the old version's volume goes.
 */
export function UpgradeCard({
    serviceInstanceId,
    environment,
    service,
}: {
    serviceInstanceId: string;
    environment: string;
    service: string;
}) {
    const queryClient = useQueryClient();
    const key = useMemo(
        () => ['database-upgrade', serviceInstanceId] as const,
        [serviceInstanceId],
    );
    const query = useQuery({
        queryKey: key,
        queryFn: ({ signal }) =>
            requestJson<DatabaseUpgrade>(
                'get',
                showRoute(serviceInstanceId).url,
                undefined,
                signal,
            ),
        refetchInterval: (current) =>
            current.state.status === 'error'
                ? 30_000
                : current.state.data?.run &&
                    working.includes(current.state.data.run.status)
                  ? 3000
                  : false,
        retry: false,
    });
    const [reviewing, setReviewing] = useState(false);
    const [rollingBack, setRollingBack] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [rollbackError, setRollbackError] = useState<string | undefined>();
    const data = query.data ?? null;

    if (data === null) {
        return null;
    }

    const set = (next: DatabaseUpgrade) => queryClient.setQueryData(key, next);
    const run = data.run;
    const runWorking = run !== null && working.includes(run.status);
    const newest = data.targets[data.targets.length - 1] ?? null;

    const post = async (
        what: string,
        url: string,
        body: unknown,
        done: string,
    ) => {
        setBusy(what);

        try {
            set(await requestJson<DatabaseUpgrade>('post', url, body));
            toast.success(done);

            return true;
        } catch (error) {
            toast.error(messageOf(error, 'That didn’t work.'));

            return false;
        } finally {
            setBusy(null);
        }
    };

    const offer =
        newest === null ? (
            <p className="px-5 py-4 type-body text-muted-foreground">
                {data.engine} {data.current} is the newest version launchroom
                offers.
            </p>
        ) : (
            <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-body">
                        {data.engine} {newest} is available
                    </span>
                    <span className="type-small text-muted-foreground">
                        {data.refusal ??
                            (data.canManage
                                ? data.estimateSeconds !== null
                                    ? `The apps stop for ${formatEstimate(data.estimateSeconds)} while the data is copied.`
                                    : 'The apps stop while the data is copied.'
                                : 'An owner or admin can upgrade it.')}
                    </span>
                </div>
                {data.canManage && (
                    <Button
                        variant="outline"
                        disabled={data.refusal !== null}
                        onClick={() => setReviewing(true)}
                    >
                        <ArrowUpCircle aria-hidden="true" />
                        Upgrade to {data.engine} {newest}
                    </Button>
                )}
            </div>
        );

    return (
        <SettingsCard
            setting="versions"
            title="Version"
            description={`${data.engine} ${data.current} in ${data.environmentName}.`}
        >
            <ServiceActivityEvents
                environment={environment}
                service={service}
                topic="upgrades"
                onChange={() =>
                    void queryClient.invalidateQueries({ queryKey: key })
                }
            />

            {run !== null && (
                <div className="flex flex-col gap-3 border-b px-5 py-4 last:border-b-0">
                    <Status
                        state={tone(run)}
                        label={heading(run)}
                        detail={
                            run.status === 'succeeded' ||
                            run.status === 'completed'
                                ? `from ${run.from}`
                                : undefined
                        }
                    />

                    {(runWorking || run.status === 'failed') && (
                        <CopySteps steps={run.steps} />
                    )}

                    {run.status === 'succeeded' && (
                        <p className="type-body text-muted-foreground">
                            {run.rows !== null &&
                                `${run.rows.toLocaleString()} rows copied and checked. `}
                            {run.retainUntil !== null &&
                                `${run.from} and its data are kept until ${day(run.retainUntil)}. Rolling back returns to them; what was written since stays with ${run.to}.`}
                        </p>
                    )}

                    {run.error !== null && (
                        <p className="type-small break-words text-muted-foreground">
                            {run.error}
                        </p>
                    )}

                    {run.warnings.length > 0 && run.status !== 'failed' && (
                        <ul className="flex flex-col gap-0.5">
                            {run.warnings.map((warning) => (
                                <li
                                    key={warning}
                                    className="type-small text-muted-foreground"
                                >
                                    {warning}
                                </li>
                            ))}
                        </ul>
                    )}

                    {(run.canCancel || run.canRollBack || run.canKeep) && (
                        <div className="flex flex-wrap gap-2">
                            {run.canCancel && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy !== null}
                                    onClick={() =>
                                        void post(
                                            'cancel',
                                            cancelRoute(serviceInstanceId).url,
                                            undefined,
                                            'Upgrade cancelled',
                                        )
                                    }
                                >
                                    {busy === 'cancel' ? (
                                        <Spinner />
                                    ) : (
                                        <X aria-hidden="true" />
                                    )}
                                    Cancel upgrade
                                </Button>
                            )}
                            {run.canRollBack && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy !== null}
                                    onClick={() => {
                                        setRollbackError(undefined);
                                        setRollingBack(true);
                                    }}
                                >
                                    <RotateCcw aria-hidden="true" />
                                    Roll back to {run.from}
                                </Button>
                            )}
                            {run.canKeep && (
                                <ConfirmPopover
                                    title={`Keep ${run.to}?`}
                                    consequence={`The volume of ${run.from} is deleted, and rolling back is no longer possible.`}
                                    confirmLabel={`Keep ${run.to}`}
                                    onConfirm={() =>
                                        post(
                                            'keep',
                                            keepRoute(serviceInstanceId).url,
                                            undefined,
                                            `${run.from} is deleted`,
                                        )
                                    }
                                >
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        disabled={busy !== null}
                                    >
                                        Keep {run.to}
                                    </Button>
                                </ConfirmPopover>
                            )}
                        </div>
                    )}
                </div>
            )}

            {!runWorking && run?.status !== 'succeeded' && offer}

            {newest !== null && (
                <UpgradeSheet
                    open={reviewing}
                    onOpenChange={setReviewing}
                    data={data}
                    serviceInstanceId={serviceInstanceId}
                    onStarted={set}
                />
            )}

            {run !== null && run.canRollBack && (
                <TypedConfirmDialog
                    open={rollingBack}
                    onOpenChange={setRollingBack}
                    title={`Roll back to ${run.from}`}
                    object={{
                        name: data.serviceName,
                        detail: data.environmentName,
                    }}
                    goesHeading="Changes"
                    goes={[
                        `The apps stop while ${data.serviceName} switches back`,
                        `${data.serviceName} runs ${run.from} with its data from the upgrade`,
                        `What was written since the upgrade stays on the volume of ${run.to}, kept for ${data.retentionDays} days`,
                    ]}
                    expected={data.slug}
                    confirmLabel={`Roll back to ${run.from}`}
                    processing={busy === 'rollback'}
                    error={rollbackError}
                    onConfirm={(typed) => {
                        setBusy('rollback');
                        requestJson<DatabaseUpgrade>(
                            'post',
                            rollbackRoute(serviceInstanceId).url,
                            { confirmation: typed },
                        )
                            .then((next) => {
                                set(next);
                                setRollingBack(false);
                                toast.success(`Rolling back to ${run.from}`);
                            })
                            .catch((error: unknown) =>
                                setRollbackError(
                                    messageOf(
                                        error,
                                        'The roll back couldn’t start.',
                                    ),
                                ),
                            )
                            .finally(() => setBusy(null));
                    }}
                />
            )}
        </SettingsCard>
    );
}
