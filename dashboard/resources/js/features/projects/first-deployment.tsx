import { Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Duration, Elapsed } from '@/components/elapsed';
import { Logo } from '@/components/logo';
import { StepIcon, STEP_STATUS_LABEL } from '@/components/steps/step-icon';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { STEP_TONE } from '@/features/canvas/first-deploy-strip';
import {
    failureVerb,
    fixAction,
    FixButton,
    LogExcerpt,
    MemoryUsers,
    SecretsForm,
} from '@/features/deployments/failure-card';
import { failureExcerpt } from '@/features/deployments/failure-excerpt';
import {
    ChangedSettings,
    UndoChangeButton,
} from '@/features/deployments/undo-change';
import { elapsedSeconds } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as deploymentShow } from '@/routes/deployments';
import firstDeploymentRoutes from '@/routes/projects/first-deployment';
import liveMomentRoutes from '@/routes/projects/live-moment';
import services from '@/routes/projects/services';
import {
    progressClosed,
    rememberProgressClosed,
    serviceState,
    stepPosition,
} from './first-deployment-state';
import { LiveMomentSlot } from './live-moment';
import { MomentAddress, MomentCard, MomentHeader } from './moment-card';
import type { MomentPlacement } from './moment-card';

type FirstDeployment = App.Data.LiveMoment.FirstDeploymentData;
type Step = App.Data.Instance.FirstAppStepData;

/**
 * One card for a first deployment on the canvas (D185, docs/08 §3.1): its
 * steps while it runs, why it failed, then "Site is live". Closing the
 * progress hides it in this tab until there is an outcome; closing the
 * outcome is kept on the server. Mounted on every canvas, so the deploy
 * toasts stay quiet for what it shows.
 */
export function FirstDeploymentSlot({
    deployment,
    moment,
    environment,
    canDeploy,
    hidden = false,
    placement = 'canvas',
}: {
    deployment: FirstDeployment | null | undefined;
    moment: App.Data.LiveMoment.LiveMomentData | null | undefined;
    environment: string;
    canDeploy: boolean;
    /** A service panel is open: it covers the card's corner. */
    hidden?: boolean;
    placement?: MomentPlacement;
}) {
    const [closed, setClosed] = useState(() => progressClosed(environment));
    const [dismissed, setDismissed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const deploying = deployment?.state === 'deploying';
    const shown = !deployment
        ? ''
        : [deployment, ...deployment.services]
              .map((item) => item.deploymentId)
              .join(' ');

    // An outcome ends what closing the progress meant.
    useEffect(() => {
        if (!deploying) {
            rememberProgressClosed(environment, false);
            setClosed(false);
        }
    }, [deploying, environment]);

    // The progress toasts of another page would repeat the card.
    useEffect(() => {
        for (const id of shown.split(' ')) {
            if (id) {
                toast.dismiss(id);
            }
        }
    }, [shown]);

    const args = { project: deployment?.projectId ?? '', environment };
    const post = (url: string) => {
        setBusy(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    let card: ReactNode = null;

    if (deployment && !hidden) {
        if (deploying && !closed) {
            card = (
                <DeployingCard
                    deployment={deployment}
                    placement={placement}
                    busy={busy}
                    onCancel={() =>
                        post(firstDeploymentRoutes.cancel(args).url)
                    }
                    onClose={() => {
                        rememberProgressClosed(environment, true);
                        setClosed(true);
                    }}
                />
            );
        } else if (!deploying && dismissed !== deployment.deploymentId) {
            card = (
                <FailedCard
                    deployment={deployment}
                    placement={placement}
                    busy={busy}
                    canDeploy={canDeploy}
                    onRetry={() => post(firstDeploymentRoutes.retry(args).url)}
                    onClose={() => {
                        setDismissed(deployment.deploymentId);
                        router.post(
                            liveMomentRoutes.dismiss(args).url,
                            {},
                            {
                                preserveScroll: true,
                                preserveState: true,
                                only: [],
                            },
                        );
                    }}
                />
            );
        }
    }

    return (
        <>
            {card}
            <LiveMomentSlot
                moment={deployment ? null : moment}
                environment={environment}
                hidden={hidden}
                placement={placement}
            />
        </>
    );
}

type CardProps = {
    deployment: FirstDeployment;
    busy?: boolean;
    onClose: () => void;
    placement?: MomentPlacement;
    className?: string;
};

/** The steps with their times, the newest line and the address. */
export function DeployingCard({
    deployment,
    busy = false,
    onCancel,
    onClose,
    placement,
    className,
}: CardProps & { onCancel: () => void }) {
    const { steps } = deployment;
    const current =
        steps.find((step) => step.status === 'running') ??
        steps.find((step) => step.status === 'pending');

    return (
        <MomentCard
            labelledBy="first-deployment-title"
            onClose={onClose}
            placement={placement}
            className={className}
        >
            <div className="flex flex-col gap-4 p-4">
                <MomentHeader
                    id="first-deployment-title"
                    title="First deployment"
                    description={
                        <>
                            {stepPosition(steps)}
                            {deployment.startedAt && (
                                <>
                                    , started{' '}
                                    <TimeAgo value={deployment.startedAt} />
                                </>
                            )}
                        </>
                    }
                    action={
                        deployment.canCancel && (
                            <Button
                                variant="ghost"
                                size="sm"
                                disabled={busy}
                                onClick={onCancel}
                            >
                                Cancel
                            </Button>
                        )
                    }
                    onClose={onClose}
                />
                <Segments steps={steps} />
                <p role="status" className="sr-only">
                    {current &&
                        `${current.label}: ${STEP_STATUS_LABEL[current.status]}`}
                </p>
                <ol className="flex flex-col gap-2.5">
                    {steps.map((step) => (
                        <li key={step.label} className="flex flex-col gap-1.5">
                            <div className="flex items-center gap-2.5 type-small">
                                <StepIcon status={step.status} size={16} />
                                <span
                                    className={cn(
                                        'flex-1',
                                        step === current
                                            ? 'font-medium'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {step.label}
                                    <span className="sr-only">
                                        {' '}
                                        {STEP_STATUS_LABEL[step.status]}
                                    </span>
                                </span>
                                {step.startedAt &&
                                    step.status !== 'skipped' && (
                                        <Elapsed
                                            since={step.startedAt}
                                            until={step.finishedAt}
                                            className="type-mono-small text-muted-foreground"
                                        />
                                    )}
                            </div>
                            {step === current && deployment.lastLine && (
                                <p
                                    className="ml-[26px] truncate type-mono-small text-muted-foreground"
                                    title={deployment.lastLine}
                                >
                                    {deployment.lastLine}
                                </p>
                            )}
                        </li>
                    ))}
                </ol>
                <Services deployment={deployment} />
                {deployment.host && (
                    <MomentAddress host={deployment.host} linked={false} />
                )}
            </div>
        </MomentCard>
    );
}

/**
 * Why it failed, in the words of the deployment page's failure card with
 * the same one-click fixes, and the next action.
 */
export function FailedCard({
    deployment,
    busy = false,
    canDeploy,
    onRetry,
    onClose,
    placement,
    className,
}: CardProps & { canDeploy: boolean; onRetry: () => void }) {
    const detail = deployment.failure;
    const explanation = detail?.failureExplanation ?? null;
    const lines = deployment.failureLogs?.lines;
    const { errorLine, excerpt, fromApp } = useMemo(
        () =>
            detail
                ? failureExcerpt(detail, lines ?? [])
                : { errorLine: null, excerpt: [], fromApp: false },
        [detail, lines],
    );
    const action = detail ? fixAction(detail, canDeploy) : null;
    const undo = canDeploy ? (detail?.undo ?? null) : null;
    const asksSecrets =
        canDeploy &&
        explanation?.action === 'provide_secrets' &&
        explanation.secrets.length > 0;
    const fixes = action !== null || undo !== null || asksSecrets;
    const reason =
        explanation?.title ??
        detail?.failure?.message?.split('\n')[0] ??
        detail?.failure?.title;
    const details = {
        project: deployment.projectId,
        environment: deployment.environmentId,
        deployment: deployment.deploymentId,
    };

    return (
        <MomentCard
            labelledBy="first-deployment-title"
            onClose={onClose}
            placement={placement}
            className={className}
        >
            <div role="alert" className="flex flex-col gap-3.5 p-4">
                <MomentHeader
                    id="first-deployment-title"
                    icon={<StepIcon status="failed" size={18} />}
                    title={
                        detail?.failure
                            ? failureVerb(detail.failure.class)
                            : 'Deploy failed'
                    }
                    description={
                        <>
                            {deployment.serviceName}
                            {deployment.startedAt && deployment.finishedAt && (
                                <>
                                    , after{' '}
                                    <Duration
                                        seconds={elapsedSeconds(
                                            deployment.startedAt,
                                            deployment.finishedAt,
                                        )}
                                    />
                                </>
                            )}
                        </>
                    }
                    onClose={onClose}
                />
                <Segments steps={deployment.steps} />
                {reason && (
                    <p className="type-label [overflow-wrap:anywhere]">
                        {reason.replace(/\.$/, '')}.
                    </p>
                )}
                {explanation?.cause && (
                    <p className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {explanation.cause}
                    </p>
                )}
                <LogExcerpt
                    lines={excerpt}
                    errorLine={errorLine}
                    app={fromApp ? deployment.serviceName : null}
                    numbers={false}
                />
                {detail && undo && (
                    <ChangedSettings detail={detail} undo={undo} />
                )}
                {(explanation?.fix ?? detail?.failure?.hint) && (
                    <p className="type-small [overflow-wrap:anywhere] text-muted-foreground">
                        {explanation?.fix ?? detail?.failure?.hint}
                    </p>
                )}
                {explanation?.memory && (
                    <MemoryUsers memory={explanation.memory} />
                )}
                {detail && asksSecrets && explanation && (
                    <SecretsForm
                        detail={detail}
                        secrets={explanation.secrets}
                    />
                )}
                <Services deployment={deployment} />
                <div className="flex flex-wrap items-center gap-2">
                    {action && !asksSecrets && <FixButton action={action} />}
                    {detail && undo && (
                        <UndoChangeButton
                            detail={detail}
                            undo={undo}
                            primary={!action && !asksSecrets}
                        />
                    )}
                    <Button
                        size="sm"
                        variant={fixes ? 'outline' : 'default'}
                        asChild
                    >
                        <Link
                            href={`${deploymentShow(details).url}${errorLine === null ? '' : `#L${errorLine}`}`}
                        >
                            {detail?.configErrors ? 'Open details' : 'Open log'}
                        </Link>
                    </Button>
                    {canDeploy && !fixes && !detail?.configErrors && (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={busy}
                            onClick={onRetry}
                        >
                            Deploy again
                        </Button>
                    )}
                </div>
            </div>
        </MomentCard>
    );
}

function Segments({ steps }: { steps: Step[] }) {
    return (
        <div aria-hidden="true" className="flex h-1.5 w-full gap-1">
            {steps.map((step) => (
                <span
                    key={step.label}
                    className={cn(
                        'flex-1 rounded-full transition-colors duration-base',
                        STEP_TONE[step.status],
                    )}
                />
            ))}
        </div>
    );
}

/** The services that deploy with it, each opening its panel. */
function Services({ deployment }: { deployment: FirstDeployment }) {
    if (deployment.services.length === 0) {
        return null;
    }

    return (
        <ul
            aria-label="Other services"
            className="-mx-2 flex flex-col border-t px-0 pt-2"
        >
            {deployment.services.map((service) => (
                <li key={service.id}>
                    <Link
                        href={
                            services.show({
                                project: deployment.projectId,
                                environment: deployment.environmentId,
                                service: service.id,
                            }).url
                        }
                        className="flex items-center gap-2.5 rounded-md px-2 py-1.5 type-small hover:bg-(--hover) focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <Logo
                            kind={service.logo}
                            name={service.name}
                            size={20}
                        />
                        <span className="min-w-0 flex-1 truncate">
                            {service.name}
                        </span>
                        <span className="text-muted-foreground">
                            {serviceState(service)}
                        </span>
                        <StepIcon
                            size={14}
                            status={
                                service.state === 'live'
                                    ? 'succeeded'
                                    : service.state === 'failed'
                                      ? 'failed'
                                      : service.step
                                        ? 'running'
                                        : 'pending'
                            }
                        />
                    </Link>
                </li>
            ))}
        </ul>
    );
}
