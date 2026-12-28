import { Link, router } from '@inertiajs/react';
import {
    ArrowUpRight,
    ChevronRight,
    DatabaseBackup,
    GitBranch,
    Globe,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { LiveCheck } from '@/components/live-check';
import { SitePreview, sitePreviewState } from '@/components/site-preview';
import { Button } from '@/components/ui/button';
import { showLiveMomentsOn } from '@/features/deployments/deploy-toasts';
import { useLiveProps } from '@/hooks/use-live-props';
import { formatDuration, listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as backupSettings } from '@/routes/backups';
import { edit as gitSettings } from '@/routes/git';
import liveMomentRoutes from '@/routes/projects/live-moment';
import services from '@/routes/projects/services';
import { MomentAddress, MomentCard, MomentHeader } from './moment-card';
import type { MomentPlacement } from './moment-card';

type Moment = App.Data.LiveMoment.LiveMomentData;
type Preview = App.Data.SitePreviews.SitePreviewData;

/** How long after going live "Site is live" asks for the picture. */
const PICTURE_WAIT_MS = 4 * 60_000;
const PICTURE_POLL_MS = 5_000;

/**
 * The preview to draw: the stored one, else "being taken" while site
 * previews are on (the capture starts a minute after going live), else,
 * and once the wait is over, the address frame without a picture.
 */
export function momentPreview(moment: Moment): Preview {
    return (
        moment.preview ?? {
            pending:
                moment.previewsOn &&
                Date.now() - Date.parse(moment.wentLiveAt) < PICTURE_WAIT_MS,
            source: null,
            host: moment.host,
            imageUrl: null,
            width: null,
            height: null,
            iconUrl: null,
            title: null,
            reason: moment.previewsOn ? null : 'off',
            takenAt: null,
        }
    );
}

/** "web went live in 1m 12s", "web and api went live in 48s". */
export function momentLine(moment: Moment): string {
    const names = listNames([moment.serviceName, ...moment.alsoLive]);

    return moment.tookSeconds === null
        ? `${names} ${moment.alsoLive.length > 0 ? 'are' : 'is'} live`
        : `${names} went live in ${formatDuration(moment.tookSeconds)}`;
}

/**
 * "Site is live" on the canvas (D166, docs/08 §3.1, design-system §8): the
 * first site of a project, a template's or an import's, once. Leads with
 * the picture of the page so you can see it is the right one, then the
 * address with Visit, how long it took, the template's first step and the
 * next steps that still apply. Follows the first deployment's card
 * (first-deployment.tsx, D185). Never blocks: it floats over the canvas's
 * top right (on phones it scrolls with the list), takes no focus, closes
 * with ✕ or Esc, and every later deploy gets the "is live" toast instead.
 * Mounted on every canvas, so the toast stays quiet for the moments it shows.
 */
export function LiveMomentSlot({
    moment,
    environment,
    hidden = false,
    placement = 'canvas',
}: {
    moment: Moment | null | undefined;
    environment: string;
    /** A service panel is open: it covers the moment's corner. */
    hidden?: boolean;
    placement?: MomentPlacement;
}) {
    const [closed, setClosed] = useState<string | null>(null);

    useEffect(() => showLiveMomentsOn(environment), [environment]);

    const waiting =
        !!moment &&
        closed !== moment.deploymentId &&
        sitePreviewState(momentPreview(moment)) === 'waiting';

    // No broadcast for pictures yet (PV): ask until it arrives.
    useLiveProps(['liveMoment'], { while: waiting, everyMs: PICTURE_POLL_MS });

    if (!moment || closed === moment.deploymentId || hidden) {
        return null;
    }

    const dismiss = () => {
        setClosed(moment.deploymentId);
        router.post(
            liveMomentRoutes.dismiss({
                project: moment.projectId,
                environment: moment.environmentId,
            }).url,
            {},
            { preserveScroll: true, preserveState: true, only: [] },
        );
    };

    return (
        <YoureLive moment={moment} onDismiss={dismiss} placement={placement} />
    );
}

type NextStep = {
    label: string;
    href: string;
    icon: LucideIcon;
};

function nextSteps(moment: Moment): NextStep[] {
    const steps: NextStep[] = [];

    if (!moment.hasCustomDomain || !moment.reachable) {
        steps.push({
            label: moment.reachable
                ? 'Use your own domain'
                : `Add the DNS record of ${moment.host}`,
            icon: Globe,
            href: services.section({
                project: moment.projectId,
                environment: moment.environmentId,
                service: moment.serviceId,
                section: 'domains',
            }).url,
        });
    }

    if (moment.suggestGit) {
        steps.push({
            label: 'Deploy on every push',
            icon: GitBranch,
            href: gitSettings().url,
        });
    }

    if (!moment.hasBackupStorage) {
        steps.push({
            label: 'Keep a backup off this server',
            icon: DatabaseBackup,
            href: `${backupSettings().url}#setup`,
        });
    }

    return steps;
}

/**
 * The template's first step (D185), such as "Create your admin account":
 * a path on the app, the service's logs, or an instruction on its own.
 */
function FirstStep({
    step,
    moment,
}: {
    step: App.Data.Templates.TemplateFirstStepData;
    moment: Moment;
}) {
    const inLogs = step.open === 'logs';

    return (
        <section className="flex flex-col gap-2 rounded-[10px] border p-3">
            <div className="flex flex-col gap-0.5">
                <h3 className="type-label">{step.title}</h3>
                {step.text && (
                    <p className="type-small text-muted-foreground">
                        {step.text}
                    </p>
                )}
            </div>
            {inLogs ? (
                <Button
                    size="sm"
                    variant="outline"
                    className="self-start"
                    asChild
                >
                    <Link
                        href={
                            services.show({
                                project: moment.projectId,
                                environment: moment.environmentId,
                                service: moment.serviceId,
                                tab: 'logs',
                            }).url
                        }
                    >
                        Open logs
                    </Link>
                </Button>
            ) : (
                step.open !== null &&
                moment.reachable && (
                    <Button
                        size="sm"
                        variant="outline"
                        className="self-start"
                        asChild
                    >
                        <a
                            href={`https://${moment.host}${step.open}`}
                            target="_blank"
                            rel="noreferrer"
                        >
                            Open {step.open}
                            <ArrowUpRight aria-hidden="true" />
                        </a>
                    </Button>
                )
            )}
        </section>
    );
}

/** The view itself: also drawn by the design gallery. */
export function YoureLive({
    moment,
    onDismiss,
    placement = 'canvas',
    className,
}: {
    moment: Moment;
    onDismiss: () => void;
    placement?: MomentPlacement;
    className?: string;
}) {
    const url = `https://${moment.host}`;
    const preview = momentPreview(moment);
    const state = sitePreviewState(preview);
    const steps = nextSteps(moment);
    const picture = (
        /* The picture replaces the waiting frame with a cross-fade. */
        <div
            key={state}
            className="motion-safe:animate-in motion-safe:duration-base motion-safe:fade-in-0"
        >
            <SitePreview
                preview={preview}
                host={moment.host}
                variant="page"
                className={cn(
                    'transition-colors duration-fast group-hover/preview:border-(--border-strong)',
                    // Without a picture the frame needs less room.
                    state === 'nothing' && 'aspect-[16/5]',
                    state === 'icon' && 'aspect-[16/8]',
                )}
            />
        </div>
    );

    return (
        <MomentCard
            labelledBy="live-moment-title"
            onClose={onDismiss}
            placement={placement}
            className={className}
        >
            {moment.reachable && (
                <a
                    href={url}
                    target="_blank"
                    rel="noreferrer"
                    tabIndex={-1}
                    aria-hidden="true"
                    className="group/preview block shrink-0 p-2 pb-0"
                >
                    {picture}
                </a>
            )}

            <div className="flex flex-col gap-4 p-4 pt-3.5">
                <MomentHeader
                    id="live-moment-title"
                    icon={<LiveCheck className="size-[18px]" />}
                    title="Site is live"
                    description={
                        <span role="status">{momentLine(moment)}</span>
                    }
                    onClose={onDismiss}
                />

                <div className="flex min-w-0 items-center gap-2">
                    <MomentAddress
                        host={moment.host}
                        linked={moment.reachable}
                    />
                    {moment.reachable && (
                        <Button asChild className="shrink-0">
                            <a href={url} target="_blank" rel="noreferrer">
                                Visit
                                <ArrowUpRight aria-hidden="true" />
                            </a>
                        </Button>
                    )}
                </div>

                {moment.firstStep && (
                    <FirstStep step={moment.firstStep} moment={moment} />
                )}

                {steps.length > 0 && (
                    <nav aria-label="Next steps">
                        <ul className="-mx-2 flex flex-col">
                            {steps.map((step) => (
                                <li key={step.label}>
                                    <Link
                                        href={step.href}
                                        className="flex items-center gap-2.5 rounded-md px-2 py-1.5 type-small hover:bg-(--hover) focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <step.icon
                                            aria-hidden="true"
                                            className="size-4 shrink-0 text-muted-foreground"
                                        />
                                        <span className="flex-1">
                                            {step.label}
                                        </span>
                                        <ChevronRight
                                            aria-hidden="true"
                                            className="size-3.5 text-muted-foreground"
                                        />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </nav>
                )}
            </div>
        </MomentCard>
    );
}
