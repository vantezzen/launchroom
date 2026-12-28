import { Elapsed } from '@/components/elapsed';
import { STEP_STATUS_LABEL } from '@/components/steps/step-icon';
import { cn } from '@/lib/utils';
import { firstDeployProgress } from './node-facts';

/** A step's segment, here and on the first deployment's card. */
export const STEP_TONE: Record<
    App.Data.Instance.FirstAppStepData['status'],
    string
> = {
    succeeded: 'bg-foreground/35',
    skipped: 'bg-foreground/15',
    running: 'bg-status-progress',
    failed: 'bg-status-error',
    pending: 'bg-hover',
};

/**
 * A service's first deploy on its canvas node (U30): the step that runs
 * with its time, how far along it is, one segment per step (Build, Start,
 * Health check, Route; the deployment page's bar in small) and the newest
 * log line, so a minute of building shows motion instead of one word.
 */
export function FirstDeployStrip({
    deploy,
    className,
}: {
    deploy: App.Data.Canvas.FirstDeployData;
    className?: string;
}) {
    const { current, done, total } = firstDeployProgress(deploy);
    const steps = deploy.steps
        .map(
            (step) =>
                `${step.label} ${STEP_STATUS_LABEL[step.status].toLowerCase()}`,
        )
        .join(', ');

    return (
        <div className={cn('flex min-w-0 flex-col gap-1.5', className)}>
            <div className="flex min-w-0 items-baseline gap-2 type-small">
                <span className="min-w-0 truncate">
                    {current?.label ?? 'Starting'}
                </span>
                {current?.status === 'running' && current.startedAt && (
                    <Elapsed
                        since={current.startedAt}
                        className="shrink-0 text-muted-foreground"
                    />
                )}
                <span className="ml-auto shrink-0 text-muted-foreground tabular-nums">
                    {Math.min(done + 1, total)} of {total}
                </span>
            </div>
            <div
                role="img"
                aria-label={`First deploy: ${steps}`}
                className="flex h-1.5 w-full gap-0.5"
            >
                {deploy.steps.map((step) => (
                    <span
                        key={step.label}
                        className={cn(
                            'flex-1 rounded-full transition-colors duration-base',
                            STEP_TONE[step.status],
                        )}
                    />
                ))}
            </div>
            {deploy.lastLine && (
                <p
                    className="truncate rounded-md bg-recessed px-2 py-1 type-mono-small text-muted-foreground"
                    title={deploy.lastLine}
                >
                    {deploy.lastLine}
                </p>
            )}
        </div>
    );
}
