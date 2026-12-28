import { vocabulary } from '@/lib/vocabulary';
import { Head, Link, router } from '@inertiajs/react';
import { Rocket, Undo2 } from 'lucide-react';
import { Callout } from '@/components/patterns/callout';
import { TimeAgo } from '@/components/time-ago';
import { useMemo, useRef, useState } from 'react';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import { Page, PageHeader } from '@/components/patterns/page';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { PendingAction } from '@/features/deployments/deployment-actions';
import { DeploymentActionDialog } from '@/features/deployments/deployment-actions';
import { liveReload } from '@/lib/live-reload';
import {
    CommitGroupCard,
    groupByCommit,
} from '@/features/deployments/commit-group';
import type { CommitGroup } from '@/features/deployments/commit-group';
import { project as projectDeployments } from '@/routes/deployments';
import { canvas } from '@/routes/projects';
import { formatDuration, dayLabel, shortSha } from '@/lib/format';
import ProjectLayout from '@/features/app-shell/project-layout';
import { ChannelEvents } from '@/components/channel-events';
import { channelName } from '@/lib/realtime';

type Summary = App.Data.Deployments.DeploymentSummaryData;

type Props = App.Data.Canvas.ProjectShellPropsData & {
    deployments: Summary[];
    stats: App.Data.Deployments.DeploymentStatsData;
    environmentOptions: App.Data.Variables.EnvironmentOptionData[];
    serviceOptions: { id: string; name: string; logo?: string }[];
    filters: {
        environment: string | null;
        service: string | null;
        status: string | null;
    };
};

const ALL = 'all';

const statuses = Object.entries<{ label: string }>(
    vocabulary.DeploymentFilter,
).map(([value, { label }]) => ({ value, label }));

function FilterSelect({
    label,
    all,
    value,
    options,
    onChange,
}: {
    label: string;
    all: string;
    value: string | null;
    options: { value: string; label: string }[];
    onChange: (value: string | null) => void;
}) {
    return (
        <Select
            value={value ?? ALL}
            onValueChange={(next) => onChange(next === ALL ? null : next)}
        >
            <SelectTrigger
                size="sm"
                className="h-8 w-auto min-w-36 gap-2"
                aria-label={label}
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent align="end">
                <SelectItem value={ALL}>{all}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/**
 * Project deployments (direction §9.6): one-line stats under the title,
 * compact filters right, then the deployments by day; each commit is a
 * calm card with one row per service (status, logo, duration against the
 * service median). Realtime: every watched environment's
 * `deployment.updated` reloads the list (polling without Reverb).
 */
export default function ProjectDeployments({
    project,
    deployments,
    stats,
    environmentOptions,
    serviceOptions,
    filters,
    abilities,
}: Props) {
    const [action, setAction] = useState<PendingAction | null>(null);
    const reloadTimer = useRef<number | null>(null);
    const days = useMemo(() => {
        const result: { label: string; groups: CommitGroup[] }[] = [];

        // Newest first by when they started (ids follow creation, not time).
        const ordered = [...deployments].sort(
            (a, b) => Date.parse(b.queuedAt) - Date.parse(a.queuedAt),
        );

        for (const group of groupByCommit(ordered)) {
            const label = dayLabel(group.deployments[0].queuedAt);
            const last = result.at(-1);

            if (last && last.label === label) {
                last.groups.push(group);
            } else {
                result.push({ label, groups: [group] });
            }
        }

        return result;
    }, [deployments]);
    const logos = useMemo(
        () =>
            new Map(
                serviceOptions.map((option) => [
                    option.id,
                    option.logo ?? 'app',
                ]),
            ),
        [serviceOptions],
    );
    // Per service and environment, the newest version that may come back:
    // the one that was live before the current one (D118).
    const rollbackTargets = useMemo(() => {
        const seen = new Set<string>();
        const targets = new Set<string>();

        for (const deployment of deployments) {
            const key = `${deployment.serviceId}|${deployment.environmentId}`;

            if (deployment.canRollback && !seen.has(key)) {
                seen.add(key);
                targets.add(deployment.id);
            }
        }

        return targets;
    }, [deployments]);
    // Live versions that a rollback brought back (D118, R1#21).
    const rolledBack = deployments.filter(
        (deployment) =>
            deployment.isActive &&
            deployment.trigger === 'rollback' &&
            deployment.stopped === null,
    );

    const filter = (next: Partial<Props['filters']>) => {
        const query = { ...filters, ...next };
        router.get(
            projectDeployments(project.id).url,
            Object.fromEntries(
                Object.entries(query).filter(([, value]) => value !== null),
            ),
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['deployments', 'filters', 'environment', 'stats'],
            },
        );
    };

    const reload = () => {
        if (reloadTimer.current !== null) {
            return;
        }

        reloadTimer.current = window.setTimeout(() => {
            reloadTimer.current = null;
            liveReload(['deployments', 'stats']);
        }, 400);
    };

    const watched = filters.environment
        ? [filters.environment]
        : environmentOptions.map((option) => option.id);
    const filtered = Boolean(
        filters.environment || filters.service || filters.status,
    );
    const summary = (
        <MetaLine>
            {`${stats.weekTotal} ${stats.weekTotal === 1 ? 'deploy' : 'deploys'} this week`}
            {stats.weekFailed > 0 && `${stats.weekFailed} failed`}
            {stats.medianDurationSeconds !== null &&
                `Median ${formatDuration(stats.medianDurationSeconds)}`}
        </MetaLine>
    );

    return (
        <>
            <Head title={`Deployments - ${project.name}`} />
            {watched.map((environment) => (
                <ChannelEvents
                    key={environment}
                    channel={channelName('environments', environment)}
                    event="deployment.updated"
                    pollMs={15_000}
                    onEvent={reload}
                />
            ))}

            <Page>
                <PageHeader
                    title="Deployments"
                    description={
                        stats.weekTotal > 0
                            ? summary
                            : 'Deployments of every service in this project, from pushes, redeploys, rollbacks and applied changes.'
                    }
                    actions={
                        <>
                            <FilterSelect
                                label="Environment"
                                all="All environments"
                                value={filters.environment}
                                options={environmentOptions.map((option) => ({
                                    value: option.id,
                                    label: option.name,
                                }))}
                                onChange={(environment) =>
                                    filter({ environment })
                                }
                            />
                            <FilterSelect
                                label="Service"
                                all="All services"
                                value={filters.service}
                                options={serviceOptions.map((option) => ({
                                    value: option.id,
                                    label: option.name,
                                }))}
                                onChange={(service) => filter({ service })}
                            />
                            <FilterSelect
                                label="Status"
                                all="Any status"
                                value={filters.status}
                                options={statuses}
                                onChange={(status) => filter({ status })}
                            />
                        </>
                    }
                />

                {rolledBack.length > 0 && (
                    <RolledBackBanner deployments={rolledBack} />
                )}

                {days.length === 0 ? (
                    filtered ? (
                        <EmptyState
                            icon={Rocket}
                            action={
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        filter({
                                            environment: null,
                                            service: null,
                                            status: null,
                                        })
                                    }
                                >
                                    Clear filters
                                </Button>
                            }
                        >
                            No deployments match these filters.
                        </EmptyState>
                    ) : (
                        <EmptyState
                            icon={Rocket}
                            action={
                                environmentOptions[0] && (
                                    <Button variant="outline" asChild>
                                        <Link
                                            href={
                                                canvas([
                                                    project.id,
                                                    environmentOptions[0].id,
                                                ]).url
                                            }
                                        >
                                            Open the canvas
                                        </Link>
                                    </Button>
                                )
                            }
                        >
                            No deployments yet. A service deploys when you push
                            to its branch, press Deploy or apply staged changes.
                        </EmptyState>
                    )
                ) : (
                    <div className="flex flex-col gap-8">
                        {days.map((day) => (
                            <section
                                key={day.label}
                                aria-label={day.label}
                                className="flex flex-col gap-3"
                            >
                                <h2 className="type-label text-muted-foreground">
                                    {day.label}
                                </h2>
                                <ol className="flex flex-col gap-3">
                                    {day.groups.map((group) => (
                                        <CommitGroupCard
                                            key={`${group.key}-${group.deployments[0].id}`}
                                            group={group}
                                            logos={logos}
                                            rollbackTargets={rollbackTargets}
                                            showEnvironment={
                                                !filters.environment &&
                                                environmentOptions.length > 1
                                            }
                                            canDeploy={abilities.deploy}
                                            onAction={setAction}
                                        />
                                    ))}
                                </ol>
                            </section>
                        ))}
                    </div>
                )}
            </Page>

            <DeploymentActionDialog
                action={action}
                onClose={() => setAction(null)}
            />
        </>
    );
}

ProjectDeployments.layout = ProjectLayout;

/**
 * "web runs an older version since 3 minutes ago" while a rollback is live
 * (D118): the list itself says it was rolled back, not only its row.
 */
function RolledBackBanner({ deployments }: { deployments: Summary[] }) {
    const first = deployments[0];
    const who = first.rollbackReason ? 'launchroom rolled it back' : null;

    return (
        <Callout
            tone="info"
            icon={<Undo2 aria-hidden="true" />}
            title={
                deployments.length === 1
                    ? `${first.serviceName} runs an older version`
                    : `${deployments.length} services run an older version`
            }
        >
            {deployments.length === 1 ? (
                <p>
                    Rolled back
                    {first.commitSha && (
                        <>
                            {' '}
                            to{' '}
                            <span className="type-mono-small">
                                {shortSha(first.commitSha)}
                            </span>
                        </>
                    )}{' '}
                    <TimeAgo value={first.queuedAt} />
                    {who ? `: ${who} after it kept crashing.` : '.'} A new
                    deploy replaces it.
                </p>
            ) : (
                <p>
                    {deployments.map((item) => item.serviceName).join(', ')}{' '}
                    were rolled back. A new deploy replaces each of them.
                </p>
            )}
        </Callout>
    );
}
