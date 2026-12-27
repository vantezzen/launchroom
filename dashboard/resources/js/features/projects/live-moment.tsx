import { Link, router } from '@inertiajs/react';
import {
    ArrowUpRight,
    ChevronRight,
    DatabaseBackup,
    GitBranch,
    Globe,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { CopyButton } from '@/components/copy-button';
import { LiveCheck } from '@/components/live-check';
import { SitePreview, sitePreviewState } from '@/components/site-preview';
import { Button } from '@/components/ui/button';
import { showLiveMomentsOn } from '@/features/deployments/deploy-toasts';
import { useLiveProps } from '@/hooks/use-live-props';
import { formatDuration, listNames } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as backupSettings } from '@/routes/backups';
import { show as deploymentShow } from '@/routes/deployments';
import { edit as gitSettings } from '@/routes/git';
import liveMomentRoutes from '@/routes/projects/live-moment';
import services from '@/routes/projects/services';

type Moment = App.Data.LiveMoment.LiveMomentData;
type Preview = App.Data.SitePreviews.SitePreviewData;

/** How long after going live "Site is live" asks for the picture. */
const PICTURE_WAIT_MS = 4 * 60_000;
const PICTURE_POLL_MS = 5_000;

/**
 * The preview to draw: the stored one, else "being taken" while site
 * previews are on (the capture starts a minute after going live), else
 * the address frame without a picture.
 */
export function momentPreview(moment: Moment): Preview {
    return (
        moment.preview ?? {
            pending: moment.previewsOn,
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
 * address with Visit, how long it took and the next steps that still
 * apply. Never blocks: it floats over the canvas's top right (on phones it
 * scrolls with the list), takes no focus, closes with ✕ or Esc, and
 * every later deploy gets the "is live" toast instead. Mounted on every
 * canvas, so the toast stays quiet for the moments it shows.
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
    placement?: 'canvas' | 'inline';
}) {
    const [closed, setClosed] = useState<string | null>(null);

    useEffect(() => showLiveMomentsOn(environment), [environment]);

    const waiting =
        !!moment &&
        closed !== moment.deploymentId &&
        sitePreviewState(momentPreview(moment)) === 'waiting' &&
        moment.previewsOn &&
        Date.now() - Date.parse(moment.wentLiveAt) < PICTURE_WAIT_MS;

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

    if (!moment.hasCustomDomain) {
        steps.push({
            label: 'Use your own domain',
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

/** The view itself: also drawn by the design gallery. */
export function YoureLive({
    moment,
    onDismiss,
    placement = 'canvas',
    className,
}: {
    moment: Moment;
    onDismiss: () => void;
    placement?: 'canvas' | 'inline';
    className?: string;
}) {
    const url = `https://${moment.host}`;
    const preview = momentPreview(moment);
    const state = sitePreviewState(preview);
    const steps = nextSteps(moment);

    // Esc closes it, unless something on top (a dialog, a menu) takes Esc.
    useEffect(() => {
        if (placement !== 'canvas') {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (
                event.key !== 'Escape' ||
                event.defaultPrevented ||
                document.querySelector(
                    '[role="dialog"], [role="menu"], [role="listbox"]',
                )
            ) {
                return;
            }

            onDismiss();
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [placement, onDismiss]);

    return (
        <aside
            aria-labelledby="live-moment-title"
            className={cn(
                // shrink-0: the phone list is a scrolling flex column,
                // which would squeeze the card and clip its footer.
                'flex shrink-0 flex-col overflow-hidden rounded-2xl border bg-card',
                placement === 'canvas'
                    ? 'pointer-events-auto absolute top-4 right-4 z-20 w-[380px] max-w-[calc(100%-2rem)] shadow-float'
                    : 'shadow-card',
                'motion-safe:animate-in motion-safe:duration-slow motion-safe:ease-enter motion-safe:fade-in-0 motion-safe:slide-in-from-top-2',
                className,
            )}
        >
            <a
                href={url}
                target="_blank"
                rel="noreferrer"
                tabIndex={-1}
                aria-hidden="true"
                className="group/preview block p-2 pb-0"
            >
                {/* The picture replaces the waiting frame with a cross-fade. */}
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
            </a>

            <div className="flex flex-col gap-4 p-4 pt-3.5">
                <header className="flex items-start gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <h2
                            id="live-moment-title"
                            className="flex items-center gap-2 type-heading"
                        >
                            <LiveCheck className="size-[18px]" />
                            Site is live
                        </h2>
                        <p
                            className="truncate type-small text-muted-foreground tabular-nums"
                            role="status"
                        >
                            {momentLine(moment)}
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label="Close"
                        title="Close (Esc)"
                        onClick={onDismiss}
                        className="-mt-1 -mr-2 shrink-0 text-muted-foreground"
                    >
                        <X aria-hidden="true" />
                    </Button>
                </header>

                <div className="flex min-w-0 items-center gap-2">
                    <div className="flex h-9 min-w-0 flex-1 items-center gap-2 rounded-[10px] border bg-(--recessed) pr-1 pl-3">
                        <a
                            href={url}
                            target="_blank"
                            rel="noreferrer"
                            className="min-w-0 flex-1 truncate rounded-sm type-mono-small text-foreground underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            title={url}
                        >
                            {moment.host}
                        </a>
                        <CopyButton value={url} label="address" size="xs" />
                    </div>
                    <Button asChild className="shrink-0">
                        <a href={url} target="_blank" rel="noreferrer">
                            Visit
                            <ArrowUpRight aria-hidden="true" />
                        </a>
                    </Button>
                </div>

                {steps.length > 0 && (
                    <nav
                        aria-label="Next steps"
                        className="flex flex-col gap-1.5"
                    >
                        <h3 className="type-small text-muted-foreground">
                            Next steps
                        </h3>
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

            <div className="flex items-center border-t bg-(--recessed) px-4 py-2.5">
                <Link
                    href={
                        deploymentShow({
                            project: moment.projectId,
                            environment: moment.environmentId,
                            deployment: moment.deploymentId,
                        }).url
                    }
                    className="inline-flex items-center gap-0.5 rounded-sm type-small text-muted-foreground underline-offset-4 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    Deployment details
                    <ChevronRight aria-hidden="true" className="size-3.5" />
                </Link>
            </div>
        </aside>
    );
}
