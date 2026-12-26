import {
    ExternalLink,
    GitBranch,
    GitCommitHorizontal,
    Globe,
} from 'lucide-react';
import { Duration, Elapsed } from '@/components/elapsed';
import { MetaLine } from '@/components/patterns/meta-line';
import type { ReactNode } from 'react';
import { Status } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import {
    branchName,
    firstLine,
    isInProgress,
    probationLine,
    triggerLabel,
} from '@/features/deployments/format';
import { cn } from '@/lib/utils';
import { DeploymentStage, DeploymentSummaryStrip } from './deployment-stage';
import { Link } from '@inertiajs/react';
import { show as serverPage } from '@/routes/servers';
import { formatBytes, plural, shortSha } from '@/lib/format';
import { CopyButton } from '@/components/copy-button';
import { SitePreview, sitePreviewState } from '@/components/site-preview';
import { DeploymentStatus } from './deployment-status';

type Detail = App.Data.Deployments.DeploymentDetailData;

/** "42 files, 1.8 MB" once an edge copied them. */
function staticFiles(
    files: App.Data.Deployments.StaticFilesData,
): string | null {
    const parts = [
        files.files !== null ? plural(files.files, 'file') : null,
        files.bytes !== null ? formatBytes(files.bytes) : null,
    ].filter((part): part is string => part !== null);

    return parts.length > 0 ? parts.join(', ') : null;
}

/** How long after going live a missing picture still counts as coming. */
const PICTURE_SOON_MS = 3 * 60_000;

/**
 * The picture of the page a finished deployment served (D166): the stored
 * preview, or, right after going live, "being taken". Null: no column.
 */
export function pagePreview(
    deployment: App.Data.Deployments.DeploymentSummaryData,
    now = Date.now(),
): App.Data.SitePreviews.SitePreviewData | null {
    if (deployment.preview) {
        // Nothing found: the facts keep the full width.
        return sitePreviewState(deployment.preview) === 'nothing'
            ? null
            : deployment.preview;
    }

    const host = deployment.urls[0]?.replace(/^https:\/\//, '') ?? null;
    const since = deployment.finishedAt ? Date.parse(deployment.finishedAt) : 0;

    if (
        host === null ||
        deployment.status !== 'active' ||
        !deployment.isActive ||
        now - since > PICTURE_SOON_MS
    ) {
        return null;
    }

    return {
        pending: true,
        source: null,
        host,
        imageUrl: null,
        width: null,
        height: null,
        iconUrl: null,
        title: null,
        reason: null,
        takenAt: null,
    };
}

function Fact({
    label,
    children,
    className,
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('flex min-w-0 flex-col gap-1.5', className)}>
            <dt className="type-small text-muted-foreground">{label}</dt>
            <dd className="min-w-0 type-body">{children}</dd>
        </div>
    );
}

/**
 * Overview card (direction §9.7). While a deployment is under way, the
 * stage sits left (`DeploymentStage`: servers, build server, step bar) and
 * the facts right. A finished one: the summary strip (headline, how long,
 * the step bar) runs across the top, and the facts don't repeat status or
 * duration. One that served a site leads with its picture on the left
 * (D166), opening the site while it is live; otherwise the facts get the
 * full width (DPL-1). A push that failed on launchroom.json
 * ran nothing: only status, source and what it would have served (DPL-4).
 * A quiet footer holds when, revision and the raw deployment id.
 */
export function OverviewCard({
    detail,
    environmentName,
    pending = false,
}: {
    detail: Detail;
    environmentName: string;
    /** Drawn from a deployment row while the page loads: the stage and "Built on" wait for it. */
    pending?: boolean;
}) {
    const deployment = detail.deployment;
    const branch = branchName(deployment.gitRef);
    const message = firstLine(deployment.commitMessage);
    const configOnly = detail.configErrors !== null;
    const probation = probationLine(deployment);
    const staged =
        !configOnly &&
        (pending ||
            isInProgress(deployment.status) ||
            deployment.status === 'ready');
    // A finished deployment's summary strip says its status and how long it
    // took: the facts below don't repeat them (D166).
    const summarised = !staged && !configOnly;
    const preview = summarised ? pagePreview(deployment) : null;
    const site =
        deployment.status === 'active' &&
        deployment.isActive &&
        !deployment.stopped
            ? (deployment.urls[0] ?? null)
            : null;

    return (
        <section
            aria-label="Overview"
            className="overflow-hidden rounded-[14px] border bg-card shadow-card"
        >
            {summarised && (
                <DeploymentSummaryStrip detail={detail} probation={probation} />
            )}
            <div
                className={cn(
                    'grid gap-6 p-5',
                    (staged || preview) &&
                        'lg:grid-cols-[minmax(0,340px)_minmax(0,1fr)] lg:gap-8',
                )}
            >
                {/* The result first (D166): the page it serves, opening it. */}
                {preview &&
                    (site ? (
                        <a
                            href={site}
                            target="_blank"
                            rel="noreferrer"
                            aria-label={`Visit ${site.replace(/^https:\/\//, '')}`}
                            className="group/preview block self-start rounded-[10px] focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                        >
                            <SitePreview
                                preview={preview}
                                variant="page"
                                className="transition-colors duration-fast group-hover/preview:border-(--border-strong)"
                            />
                        </a>
                    ) : (
                        <SitePreview
                            preview={preview}
                            variant="page"
                            className="self-start"
                        />
                    ))}
                {staged &&
                    (pending ? (
                        <div
                            aria-hidden="true"
                            className="rounded-[10px] border bg-recessed lg:h-full lg:min-h-60"
                        />
                    ) : (
                        <DeploymentStage detail={detail} />
                    ))}
                <dl
                    className={cn(
                        'grid min-w-0 grid-cols-2 content-start gap-x-6 gap-y-6',
                        preview ? 'sm:grid-cols-3' : 'sm:grid-cols-4',
                    )}
                >
                    {!summarised && (
                        <Fact label="Status">
                            <span aria-live="polite">
                                {configOnly ? (
                                    <Status
                                        state="failed"
                                        label="Not deployed"
                                    />
                                ) : (
                                    <DeploymentStatus deployment={deployment} />
                                )}
                            </span>
                            {probation && (
                                <span className="mt-1 block type-small text-muted-foreground">
                                    {probation}
                                </span>
                            )}
                        </Fact>
                    )}
                    {deployment.rollbackReason && (
                        <Fact
                            label="Rolled back automatically"
                            className={cn(
                                'col-span-2',
                                preview ? 'sm:col-span-3' : 'sm:col-span-4',
                            )}
                        >
                            <span className="block max-w-[72ch]">
                                {deployment.rollbackReason}
                            </span>
                        </Fact>
                    )}
                    {!configOnly && (
                        <>
                            {!summarised && (
                                <Fact label="Duration">
                                    {deployment.durationSeconds !== null ? (
                                        <Duration
                                            seconds={deployment.durationSeconds}
                                        />
                                    ) : (
                                        <Elapsed
                                            since={deployment.startedAt}
                                            until={deployment.finishedAt}
                                            fallback={
                                                <span className="text-muted-foreground">
                                                    Not started
                                                </span>
                                            }
                                        />
                                    )}
                                </Fact>
                            )}
                            <Fact label="Environment">{environmentName}</Fact>
                            <Fact label="Built on">
                                {pending ? null : detail.buildServer ? (
                                    <Link
                                        href={serverPage(detail.buildServer.id)}
                                        className="underline-offset-4 hover:underline"
                                    >
                                        {detail.buildServer.name}
                                    </Link>
                                ) : (
                                    (detail.builtOn ?? (
                                        <span className="text-muted-foreground">
                                            {deployment.status === 'building'
                                                ? 'Waiting for a build server'
                                                : deployment.trigger ===
                                                        'rollback' ||
                                                    deployment.trigger ===
                                                        'manual'
                                                  ? 'Reused image'
                                                  : 'No build'}
                                        </span>
                                    ))
                                )}
                            </Fact>
                            {detail.servedByEdge && (
                                <Fact label="Runs" className="col-span-2">
                                    Served by the edge
                                    {staticFiles(detail.servedByEdge) && (
                                        <span className="mt-1 block type-small text-muted-foreground tabular-nums">
                                            {staticFiles(detail.servedByEdge)}
                                        </span>
                                    )}
                                </Fact>
                            )}
                        </>
                    )}
                    <Fact
                        label="Source"
                        className={cn(
                            'col-span-2',
                            preview ? 'sm:col-span-3' : 'sm:col-span-4',
                        )}
                    >
                        {deployment.commitSha ? (
                            <span className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                                {branch && (
                                    <span className="inline-flex items-center gap-1.5 type-mono">
                                        <GitBranch
                                            aria-hidden="true"
                                            className="size-3.5 text-muted-foreground"
                                        />
                                        {branch}
                                    </span>
                                )}
                                <span className="inline-flex min-w-0 items-center gap-1.5">
                                    <GitCommitHorizontal
                                        aria-hidden="true"
                                        className="size-3.5 shrink-0 text-muted-foreground"
                                    />
                                    <span className="type-mono">
                                        {shortSha(deployment.commitSha)}
                                    </span>
                                    {message && (
                                        <span className="truncate">
                                            {message}
                                        </span>
                                    )}
                                </span>
                            </span>
                        ) : (
                            <MetaLine className="text-muted-foreground">
                                {triggerLabel(deployment.trigger)}
                                {detail.revision !== null &&
                                    `revision ${detail.revision}`}
                            </MetaLine>
                        )}
                    </Fact>
                    <Fact
                        label={
                            deployment.status === 'failed'
                                ? 'Would have served'
                                : 'Domains'
                        }
                        className={cn(
                            'col-span-2',
                            preview ? 'sm:col-span-3' : 'sm:col-span-4',
                        )}
                    >
                        {deployment.urls.length > 0 ? (
                            <ul className="flex flex-col gap-1">
                                {deployment.urls.map((url) => (
                                    <li key={url}>
                                        <a
                                            href={url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex max-w-full items-center gap-1.5 type-mono hover:underline"
                                        >
                                            <Globe
                                                aria-hidden="true"
                                                className="size-3.5 shrink-0 text-muted-foreground"
                                            />
                                            <span className="truncate">
                                                {url.replace(/^https:\/\//, '')}
                                            </span>
                                            <ExternalLink
                                                aria-hidden="true"
                                                className="size-3 shrink-0 text-muted-foreground"
                                            />
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <span className="text-muted-foreground">
                                Private: reachable from other services only
                            </span>
                        )}
                    </Fact>
                </dl>
            </div>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 border-t bg-(--recessed) px-5 py-2.5 type-small text-muted-foreground">
                <span>
                    Created <TimeAgo value={deployment.queuedAt} />
                </span>
                {detail.revision !== null && (
                    <span>Revision {detail.revision}</span>
                )}
                <span className="ml-auto inline-flex items-center gap-1">
                    <span className="type-mono-small">{deployment.id}</span>
                    <CopyButton
                        value={deployment.id}
                        label="deployment id"
                        size="xs"
                    />
                </span>
            </div>
        </section>
    );
}
