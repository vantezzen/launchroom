import { Link, router } from '@inertiajs/react';
import { ChevronDown, History } from 'lucide-react';
import { useMemo, useState } from 'react';
import { TimeRangeSelect } from '@/components/charts/time-range-select';
import { AttentionSummary } from '@/components/patterns/attention-summary';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import { Button } from '@/components/ui/button';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { dayLabel } from '@/lib/format';
import type { TimeRangeOption } from '@/lib/observe-scope';
import { Toggle } from '@/components/ui/toggle';
import type { Burst } from './bursts';
import { groupActivity } from './bursts';
import { entryIcon, openOnlyHref } from './entry';
import type { Filters } from './entry';

type Entry = App.Data.Activity.ActivityEntryData;
type ActivityKindFilter =
    | 'all'
    | 'deploys'
    | 'promotions'
    | 'changes'
    | 'team'
    | 'alerts'
    | 'recoveries';

function capitalise(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function Outcome({ entry }: { entry: Entry }) {
    if (entry.status !== 'failed' && entry.status !== 'deploying') {
        return null;
    }

    return (
        <span className="inline-flex items-center gap-1 align-[-0.125em] type-small text-muted-foreground">
            <StatusIcon
                state={entry.status === 'failed' ? 'failed' : 'progress'}
            />
            {entry.status === 'failed' ? 'Failed' : 'Deploying'}
        </span>
    );
}

function Item({
    burst,
    showProject,
    hideActor = false,
}: {
    burst: Burst;
    showProject: boolean;
    /** Under a "mara in shop" heading: the sentence starts with the verb. */
    hideActor?: boolean;
}) {
    const { entry, earlier } = burst;
    const [open, setOpen] = useState(false);
    const Icon = entryIcon(entry);
    // Alerts are things that happened, not something someone did.
    const sentence =
        entry.kind === 'alert' ? (
            <span className="text-foreground">{entry.title}</span>
        ) : hideActor ? (
            <span className="text-foreground">{capitalise(entry.title)}</span>
        ) : (
            <>
                <span className="font-medium text-foreground">
                    {entry.actor ?? 'launchroom'}
                </span>{' '}
                {entry.title}
            </>
        );

    return (
        <li
            className={cn(
                'relative flex min-h-16 items-center gap-3.5 py-3 pr-4 transition-colors duration-fast hover:bg-(--hover)/50',
                hideActor ? 'pl-8 sm:pl-12' : 'pl-4',
            )}
        >
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full border bg-card text-muted-foreground">
                <Icon aria-hidden="true" className="size-4" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <p className="type-body text-muted-foreground">
                    {entry.href ? (
                        <Link
                            href={entry.href}
                            className="outline-none after:absolute after:inset-0 focus-visible:underline"
                        >
                            {sentence}
                        </Link>
                    ) : (
                        sentence
                    )}
                    {(entry.status === 'failed' ||
                        entry.status === 'deploying') && (
                        <span className="ml-2">
                            <Outcome entry={entry} />
                        </span>
                    )}
                    {earlier.length > 0 && (
                        <button
                            type="button"
                            aria-expanded={open}
                            onClick={() => setOpen((value) => !value)}
                            className="relative z-10 ml-2 inline-flex h-5 items-center rounded-full border px-1.5 align-[0.0625em] type-small text-muted-foreground tabular-nums hover:bg-(--hover) hover:text-foreground focus-visible:outline-2 focus-visible:outline-(--signal)"
                        >
                            {earlier.length + 1} times
                        </button>
                    )}
                    {entry.kind === 'alert' && entry.topic !== 'closed' && (
                        <span className="ml-2 inline-flex items-center gap-1 align-[-0.125em] type-small text-muted-foreground">
                            <StatusIcon
                                state={
                                    entry.status === 'resolved'
                                        ? 'active'
                                        : entry.severity === 'critical'
                                          ? 'failed'
                                          : 'warning'
                                }
                            />
                            {entry.status === 'resolved' ? 'Resolved' : 'Open'}
                        </span>
                    )}
                </p>
                {open && (
                    <ul className="relative z-10 mt-1 flex flex-col gap-1 border-l pl-3">
                        {earlier.map((item) => (
                            <li
                                key={item.id}
                                className="flex items-center gap-2 type-small text-muted-foreground"
                            >
                                <TimeAgo value={item.at} />
                                <Outcome entry={item} />
                                {item.sha && (
                                    <span className="type-mono-small">
                                        {item.sha}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {(entry.detail || entry.sha) && (
                    <p className="flex min-w-0 items-baseline gap-2 type-small text-muted-foreground">
                        {entry.sha && (
                            <span className="shrink-0 type-mono-small">
                                {entry.sha}
                            </span>
                        )}
                        {entry.detail && (
                            <span className="line-clamp-2 [overflow-wrap:anywhere]">
                                {entry.detail}
                            </span>
                        )}
                    </p>
                )}
            </div>
            <div className="flex shrink-0 flex-col items-end gap-0.5 type-small text-muted-foreground">
                <TimeAgo value={entry.at} />
                {showProject && entry.projectName && (
                    <span className="max-sm:hidden">{entry.projectName}</span>
                )}
            </div>
        </li>
    );
}

const KINDS: TimeRangeOption<ActivityKindFilter>[] = [
    { value: 'all', label: 'All' },
    { value: 'deploys', label: 'Deploys' },
    { value: 'promotions', label: 'Promotions' },
    { value: 'changes', label: 'Changes' },
    { value: 'team', label: 'Team' },
    { value: 'alerts', label: 'Alerts' },
    { value: 'recoveries', label: 'Recoveries' },
];

/**
 * The activity feed (direction §5.4): items grouped by day, an icon per
 * kind, "**mara** deployed api and web to production" with the commit
 * underneath, and the age right. Only failures and running deploys carry a
 * status mark, so the page stays calm. Identical events close together
 * collapse into one row with a count, and a person's run of changes in
 * one project shares one heading (`groupActivity`). Filters: kind and person (and project on the
 * team page); changing one is a GET visit, so the URL is shareable.
 */
export function ActivityFeed({
    entries,
    url,
    filters,
    projects,
    people = [],
    teamKinds = true,
    openAlerts,
    hasMore = false,
}: {
    entries: Entry[];
    /** The page URL the filters apply to. */
    url: string;
    filters: Filters;
    /** Team page: the project filter's options (also shows the project per item). */
    projects?: App.Data.Canvas.ProjectLinkData[];
    /** The team's members, for the person filter. */
    people?: App.Data.Activity.ActivityPersonData[];
    teamKinds?: boolean;
    /** Alerts still firing, pinned above the feed. */
    openAlerts?: App.Data.Activity.ActivityOpenAlertsData;
    /** More entries exist past `filters.limit` ("Load older"). */
    hasMore?: boolean;
}) {
    const [loading, setLoading] = useState(false);
    const days = useMemo(() => {
        const result: { label: string; entries: Entry[] }[] = [];

        for (const entry of entries) {
            const label = dayLabel(entry.at);
            const last = result.at(-1);

            if (last?.label === label) {
                last.entries.push(entry);
            } else {
                result.push({ label, entries: [entry] });
            }
        }

        return result;
    }, [entries]);

    const visit = (next: Partial<Filters>) => {
        // A new filter starts at the first page again; "Load older" sets one.
        const query: Partial<Filters> = {
            ...filters,
            limit: undefined,
            ...next,
        };

        // "Open only" belongs to the Alerts filter.
        if (query.kind !== 'alerts') {
            query.state = null;
        }

        router.get(
            url,
            Object.fromEntries(
                Object.entries(query).filter(
                    ([, value]) =>
                        value !== null &&
                        value !== undefined &&
                        value !== 'all',
                ),
            ),
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['entries', 'filters', 'hasMore', 'openAlerts'],
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    };
    const limit = filters.limit ?? PAGE;
    const pinned =
        openAlerts && filters.state !== 'open' && !filters.person
            ? openAlerts
            : undefined;

    return (
        <div className="flex flex-col gap-8">
            <div className="flex flex-wrap items-center gap-3">
                <TimeRangeSelect<ActivityKindFilter>
                    value={(filters.kind as ActivityKindFilter | null) ?? 'all'}
                    onChange={(kind) =>
                        visit({
                            kind,
                            ...(kind === 'alerts' || kind === 'recoveries'
                                ? { person: null }
                                : {}),
                        })
                    }
                    options={
                        teamKinds
                            ? KINDS
                            : KINDS.filter((kind) => kind.value !== 'team')
                    }
                    label="Kind"
                />
                {filters.kind === 'alerts' && (
                    <Toggle
                        size="sm"
                        variant="outline"
                        pressed={filters.state === 'open'}
                        onPressedChange={(pressed) =>
                            visit({ state: pressed ? 'open' : null })
                        }
                        className="h-8 type-label"
                    >
                        Open only
                    </Toggle>
                )}
                {projects && projects.length > 1 && (
                    <FeedSelect
                        label="Project"
                        all="All projects"
                        value={filters.project}
                        options={projects}
                        onChange={(project) => visit({ project })}
                    />
                )}
                {people.length > 1 && (
                    <FeedSelect
                        label="Person"
                        all="Everyone"
                        value={filters.person ?? null}
                        options={people}
                        onChange={(person) =>
                            visit({
                                person,
                                // Nobody does these: they'd always be empty.
                                ...(person &&
                                (filters.kind === 'alerts' ||
                                    filters.kind === 'recoveries')
                                    ? { kind: null }
                                    : {}),
                            })
                        }
                    />
                )}
            </div>

            {pinned && (
                <OpenAlerts
                    alerts={pinned}
                    showProject={Boolean(projects) && !filters.project}
                    allHref={openOnlyHref(url, filters)}
                />
            )}

            {days.length === 0 ? (
                <EmptyState icon={History}>
                    {filters.state === 'open'
                        ? 'No open alerts.'
                        : filters.kind === 'recoveries' && !filters.project
                          ? 'Automatic restarts and rollbacks appear here.'
                          : filters.kind || filters.project || filters.person
                            ? 'No matching activity yet.'
                            : 'Deploys, promotions and changes will show up here.'}
                </EmptyState>
            ) : (
                days.map((day) => (
                    <section
                        key={day.label}
                        aria-label={day.label}
                        className="flex flex-col gap-3"
                    >
                        <h2 className="type-label text-muted-foreground">
                            {day.label}
                        </h2>
                        <ol
                            className={cn(
                                'flex flex-col divide-y overflow-hidden rounded-[14px] border bg-card shadow-card',
                            )}
                        >
                            {groupActivity(day.entries).map((cluster) =>
                                cluster.bursts.length === 1 ? (
                                    <Item
                                        key={cluster.key}
                                        burst={cluster.bursts[0]}
                                        showProject={Boolean(projects)}
                                    />
                                ) : (
                                    <li
                                        key={cluster.key}
                                        className="flex flex-col"
                                    >
                                        <p className="px-4 pt-3 type-body text-muted-foreground">
                                            <span className="font-medium text-foreground">
                                                {cluster.actor}
                                            </span>
                                            {cluster.projectName &&
                                                ` in ${cluster.projectName}`}
                                        </p>
                                        <ol className="flex flex-col">
                                            {cluster.bursts.map((burst) => (
                                                <Item
                                                    key={burst.entry.id}
                                                    burst={burst}
                                                    showProject={false}
                                                    hideActor
                                                />
                                            ))}
                                        </ol>
                                    </li>
                                ),
                            )}
                        </ol>
                    </section>
                ))
            )}

            {hasMore && (
                <Button
                    variant="outline"
                    className="self-center"
                    disabled={loading}
                    onClick={() => visit({ ...filters, limit: limit + PAGE })}
                >
                    <ChevronDown aria-hidden="true" />
                    {loading ? 'Loading…' : 'Load older'}
                </Button>
            )}
        </div>
    );
}

/** One of the feed's drop-down filters; "all" clears it. */
function FeedSelect({
    label,
    all,
    value,
    options,
    onChange,
}: {
    label: string;
    all: string;
    value: string | null;
    options: { id: string; name: string }[];
    onChange: (value: string | null) => void;
}) {
    return (
        <Select
            value={value ?? 'all'}
            onValueChange={(next) => onChange(next === 'all' ? null : next)}
        >
            <SelectTrigger
                size="sm"
                className="h-9 w-auto min-w-40 gap-2"
                aria-label={label}
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="all">{all}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.id} value={option.id}>
                        {option.name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** Entries per "Load older" (ActivityFiltersData::PAGE). */
const PAGE = 50;

/**
 * The alerts still firing, above the feed (U41): the count, the three
 * most urgent with their two-line summary, and the rest behind the Open
 * only filter. Nothing shows while nothing is open.
 */
function OpenAlerts({
    alerts,
    showProject,
    allHref,
}: {
    alerts: App.Data.Activity.ActivityOpenAlertsData;
    showProject: boolean;
    /** The feed filtered to open alerts. */
    allHref: string;
}) {
    return (
        <AttentionSummary
            title="Open alerts"
            total={alerts.total}
            limit={3}
            more={{
                href: allHref,
                label: `Show all ${alerts.total} open alerts`,
            }}
            items={alerts.entries.slice(0, 3).map((entry) => ({
                id: entry.id,
                tone: entry.severity === 'critical' ? 'error' : 'warning',
                title: entry.title,
                href: entry.href ?? undefined,
                detail: (
                    <span className="flex flex-col gap-0.5">
                        {entry.detail && (
                            <span className="line-clamp-2">{entry.detail}</span>
                        )}
                        <MetaLine className="text-faint">
                            {showProject && entry.projectName}
                            <span>
                                Opened <TimeAgo value={entry.at} />
                            </span>
                        </MetaLine>
                    </span>
                ),
            }))}
        />
    );
}
