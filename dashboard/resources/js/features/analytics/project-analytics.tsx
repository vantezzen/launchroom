import { Link } from '@inertiajs/react';
import { useQuery } from '@tanstack/react-query';
import { ScrollText, TriangleAlert } from 'lucide-react';
import { useMemo } from 'react';
import { StackedBars } from '@/components/charts/stacked-bars';
import { StatTile } from '@/components/charts/stat-tile';
import { Logo } from '@/components/logo';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import { Section } from '@/components/patterns/section';
import {
    AnalyticsHeader,
    useAnalyticsService,
} from '@/features/analytics/analytics-header';
import { TrafficEmptyState } from '@/features/analytics/traffic-empty-state';
import { ErrorTile, requestsDelta } from '@/features/analytics/error-tile';
import {
    agentRows,
    errorFigure,
    pathRows,
    referrerRows,
    share,
    statusSeries,
} from '@/features/analytics/shape';
import type { PathRow, ShareRow } from '@/features/analytics/shape';
import { delta, deployMarkers } from '@/features/metrics/format';
import { requestJson } from '@/lib/http';
import { logsHref } from '@/lib/links';
import { useLiveProps } from '@/hooks/use-live-props';
import { useObserveScope } from '@/hooks/use-observe-scope';
import {
    bucketWords,
    formatWindow,
    RANGE_SETS,
    rangeWords,
} from '@/lib/observe-scope';
import { cn } from '@/lib/utils';
import { analytics as analyticsRoute } from '@/routes/projects';
import { index as securityRoute } from '@/routes/security';
import { formatCompact, formatShare } from '@/lib/format';
import type { ChartDrill } from '@/lib/observe-scope';

type Analytics = App.Data.Analytics.AnalyticsData;
type Split = App.Data.Analytics.AnalyticsSplitData;
type Service = App.Data.Metrics.MetricsServiceData;
type Range = (typeof RANGE_SETS.analytics)[number];

const card =
    'rounded-[14px] border bg-card shadow-[0_1px_2px_rgb(0_0_0/0.04)] dark:shadow-none';

/**
 * Project → Analytics → Traffic (docs/15 §5.4, D75): how many requests the
 * environment's services served and of what kind. Requests per hour (per
 * day for a month) stacked by status class, totals with the change against the period
 * before, the top paths with their error shares, referrer hosts, client
 * classes, and the split by server and service. Refetched every minute.
 */
export function ProjectAnalytics({
    project,
    environment,
    environmentName,
    services,
    initialService,
    readiness,
    canDeploy,
}: {
    project: string;
    environment: string;
    environmentName: string;
    services: Service[];
    initialService: string | null;
    /** Why there would be no requests (D109), from the page props. */
    readiness: App.Data.Analytics.TrafficReadinessData;
    canDeploy: boolean;
}) {
    // The observe scope (lib/observe-scope.ts): range and service in the
    // URL, shared with Resources and Logs. The URL wins over the props
    // (history entries keep the props of the first visit).
    const scope = useObserveScope(RANGE_SETS.analytics);
    const { range, setRange, snapped } = scope;
    const [focus, setService] = useAnalyticsService(
        scope,
        services,
        initialService,
    );
    const selected = focus?.id ?? null;

    const { data, isError } = useQuery({
        queryKey: ['project-analytics', project, environment, selected, range],
        queryFn: ({ signal }) =>
            requestJson<Analytics>(
                'get',
                analyticsRoute(project, {
                    query: {
                        environment,
                        range,
                        ...(selected ? { service: selected } : {}),
                    },
                }).url,
                undefined,
                signal,
            ),
        refetchInterval: 60_000,
        retry: false,
        staleTime: 30_000,
        placeholderData: (previous) => previous,
    });

    const times = useMemo(
        () => (data?.timestamps ?? []).map((t) => Date.parse(t)),
        [data],
    );
    const serviceName = focus?.name;
    const unit = bucketWords(data?.bucketSeconds ?? 3600);

    // While nothing serves, the cause can change (someone presses Start).
    useLiveProps(['readiness'], {
        while: data?.totals.requests === 0 && readiness.reason !== 'waiting',
        everyMs: 15_000,
    });

    return (
        <>
            <AnalyticsHeader
                project={project}
                environment={environment}
                environmentName={environmentName}
                view="traffic"
                services={services}
                service={focus}
                onService={setService}
                range={range}
                rangePage="analytics"
                onRange={setRange}
                snapped={snapped}
            />

            {isError && !data ? (
                <EmptyState variant="framed">
                    Analytics could not be loaded. The page tries again every
                    minute.
                </EmptyState>
            ) : !data ? (
                <div
                    aria-hidden="true"
                    className="flex animate-skeleton-in flex-col gap-4"
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {[0, 1, 2, 3].map((i) => (
                            <div key={i} className={cn(card, 'h-[112px]')} />
                        ))}
                    </div>
                    <div className={cn(card, 'h-[300px]')} />
                </div>
            ) : data.totals.requests === 0 ? (
                <TrafficEmptyState
                    readiness={readiness}
                    service={focus}
                    where={environmentName}
                    range={range}
                    canFix={canDeploy}
                />
            ) : (
                <TrafficReport
                    data={data}
                    times={times}
                    range={range}
                    unit={unit}
                    showServices={selected === null}
                    services={services}
                    onPickService={setService}
                    securityHref={
                        securityRoute({
                            query: selected
                                ? { service: selected }
                                : { project },
                        }).url + '#firewall'
                    }
                    errorsHref={logsHref({
                        project,
                        environment,
                        service: selected,
                        q: 'level:error',
                        range,
                    })}
                    drill={(span) => {
                        const name = serviceName
                            ? `service:${/\s/.test(serviceName) ? `"${serviceName}"` : serviceName} `
                            : '';

                        return [
                            {
                                label: `Logs from ${formatWindow(span)}`,
                                href: logsHref({
                                    project,
                                    environment,
                                    service: selected,
                                    window: span,
                                }),
                                icon: ScrollText,
                            },
                            {
                                label: `Errors from ${formatWindow(span)}`,
                                href: logsHref({
                                    project,
                                    environment,
                                    q: `${name}level:error`,
                                    window: span,
                                }),
                                icon: TriangleAlert,
                            },
                        ];
                    }}
                />
            )}
        </>
    );
}

export function TrafficReport({
    data,
    times,
    range,
    unit,
    showServices,
    services,
    onPickService,
    securityHref,
    errorsHref,
    drill,
}: {
    data: Analytics;
    times: number[];
    range: Range;
    unit: string;
    showServices: boolean;
    services: Service[];
    onPickService: (id: string) => void;
    /** The Security page scoped like this view, at its firewall section. */
    securityHref: string;
    /** Logs of this view's range filtered to errors (the Server errors tile). */
    errorsHref: string;
    drill: ChartDrill;
}) {
    const totals = data.totals;
    const blocked = share(totals.blocked, totals.requests);
    const peak = Math.max(
        ...times.map(
            (_, i) =>
                data.status2xx[i] +
                data.status3xx[i] +
                data.status4xx[i] +
                data.status5xx[i] +
                data.blocked[i] +
                data.statusOther[i],
        ),
    );

    return (
        <div className="flex flex-col gap-8">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatTile
                    label="Requests"
                    value={formatCompact(totals.requests)}
                    unit="total"
                    delta={requestsDelta(
                        totals.requests,
                        totals.previousRequests,
                    )}
                    hint={`Peak ${formatCompact(peak)} per ${unit}`}
                />
                <ErrorTile
                    label="Server errors"
                    errors={totals.status5xx}
                    requests={totals.requests}
                    delta={delta(
                        totals.errorRatePct,
                        totals.previousErrorRatePct,
                        'lowerIsBetter',
                        0.1,
                    )}
                    what="answered with an error by your apps"
                    action={
                        totals.status5xx > 0 && (
                            <Link
                                href={errorsHref}
                                className="type-small text-muted-foreground hover:text-foreground"
                            >
                                See in Logs
                            </Link>
                        )
                    }
                />
                <ErrorTile
                    label="Client errors"
                    errors={totals.status4xx}
                    requests={totals.requests}
                    what="not found, not allowed and similar"
                />
                <StatTile
                    label="Blocked"
                    value={formatCompact(totals.blocked)}
                    unit="total"
                    delta={delta(totals.blocked, totals.previousBlocked)}
                    hint={
                        totals.blocked > 0
                            ? `${formatShare(blocked)} of requests, refused by the firewall`
                            : 'Nothing refused by the firewall'
                    }
                    action={
                        <Link
                            href={securityHref}
                            className="type-small text-muted-foreground hover:text-foreground"
                        >
                            Firewall
                        </Link>
                    }
                />
            </div>

            <Section
                title={`Requests per ${unit}`}
                description={`Requests your services answered, by response type, ${rangeWords(range)}.`}
            >
                <div className={cn(card, 'p-5')}>
                    <StackedBars
                        title={`Requests per ${unit}, ${rangeWords(range)}`}
                        times={times}
                        bucketMs={data.bucketSeconds * 1000}
                        series={statusSeries(data)}
                        height={240}
                        markers={deployMarkers(data.deploys)}
                        drill={drill}
                    />
                </div>
            </Section>

            {data.pathRequests === 0 ? (
                <TopPaths data={data} />
            ) : (
                <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                    <TopPaths data={data} />
                    <div className="flex flex-col gap-8">
                        <ShareList
                            title="Referrers"
                            description="Sites that linked here"
                            rows={referrerRows(data)}
                            empty="No requests came from other sites."
                            mono
                        />
                        <ShareList
                            title="Clients"
                            description="Based on the user agent only"
                            rows={agentRows(data)}
                            empty="No client information yet."
                        />
                    </div>
                </div>
            )}

            {data.servers.length > 1 && (
                <SplitList
                    title="Servers"
                    description="Which servers answered the requests"
                    rows={data.servers}
                    total={totals.requests}
                />
            )}

            {showServices && data.services.length > 1 && (
                <SplitList
                    title="Services"
                    description="Select one to see its paths"
                    rows={data.services}
                    total={totals.requests}
                    services={services}
                    onPick={onPickService}
                />
            )}
        </div>
    );
}

function TopPaths({ data }: { data: Analytics }) {
    const rows = pathRows(data);
    const waiting = data.pathRequests === 0;

    return (
        <Section
            title="Top paths"
            description="IDs are shown as :id. Query strings are not stored."
        >
            {waiting ? (
                <EmptyState variant="framed">
                    {data.serversWithoutPaths.length > 0
                        ? `Update ${data.serversWithoutPaths.join(', ')} to see the most requested paths.`
                        : 'The most requested paths appear here within 10 minutes of the first request.'}
                </EmptyState>
            ) : (
                <div className={cn(card, 'overflow-hidden')}>
                    <table className="w-full table-fixed type-small tabular-nums">
                        <caption className="sr-only">
                            Most requested paths with their share of requests
                            and error rates
                        </caption>
                        <thead className="text-left text-muted-foreground">
                            <tr className="border-b">
                                <th
                                    scope="col"
                                    className="px-4 py-2.5 font-medium"
                                >
                                    Path
                                </th>
                                <th
                                    scope="col"
                                    className="w-24 px-4 py-2.5 text-right font-medium sm:w-36"
                                >
                                    Requests
                                </th>
                                <th
                                    scope="col"
                                    className="hidden w-32 px-4 py-2.5 text-right font-medium sm:table-cell"
                                    title="Responses with a 4xx status: not found, not allowed, bad request"
                                >
                                    Not found etc.
                                </th>
                                <th
                                    scope="col"
                                    className="w-28 px-4 py-2.5 text-right font-medium"
                                    title="Responses with a 5xx status: your app failed to answer"
                                >
                                    Server errors
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr
                                    key={row.key}
                                    className="border-b last:border-0"
                                >
                                    <th
                                        scope="row"
                                        className="relative px-4 py-2 text-left font-normal"
                                    >
                                        <span
                                            aria-hidden="true"
                                            className="absolute inset-y-1 left-0 rounded-r-sm bg-(--signal-soft)"
                                            style={{
                                                width: `${Math.max(row.sharePct, 0.5)}%`,
                                            }}
                                        />
                                        <span
                                            className={cn(
                                                'relative block truncate',
                                                row.other
                                                    ? 'text-muted-foreground'
                                                    : 'font-mono',
                                            )}
                                            title={row.path}
                                        >
                                            {row.path}
                                        </span>
                                        {row.blocked > 0 && (
                                            <span className="relative mt-0.5 block text-muted-foreground">
                                                {formatCompact(row.blocked)}{' '}
                                                blocked by the firewall
                                            </span>
                                        )}
                                    </th>
                                    <td className="px-4 py-2 text-right">
                                        {formatCompact(row.requests)}
                                        <span className="ml-1.5 hidden text-muted-foreground sm:inline">
                                            {formatShare(row.sharePct)}
                                        </span>
                                    </td>
                                    <ErrorCell
                                        row={row}
                                        errors={row.status4xx}
                                        className="hidden sm:table-cell"
                                    />
                                    <ErrorCell
                                        row={row}
                                        errors={row.status5xx}
                                        tone
                                    />
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Section>
    );
}

/**
 * A path's error figure (D125): the share from MIN_REQUESTS requests on,
 * the count below that ("1 of 5 requests" in the tooltip). Only a share
 * of server errors turns red.
 */
function ErrorCell({
    row,
    errors,
    tone = false,
    className,
}: {
    row: PathRow;
    errors: number;
    tone?: boolean;
    className?: string;
}) {
    if (row.other) {
        return <td className={cn('px-4 py-2 text-right', className)}>–</td>;
    }

    const figure = errorFigure(errors, row.requests);

    return (
        <td
            className={cn(
                'px-4 py-2 text-right',
                tone && figure.alarming
                    ? 'text-status-error'
                    : 'text-muted-foreground',
                className,
            )}
            title={figure.words}
        >
            {figure.value}
        </td>
    );
}

function ShareList({
    title,
    description,
    rows,
    empty,
    mono = false,
}: {
    title: string;
    description: string;
    rows: ShareRow[];
    empty: string;
    mono?: boolean;
}) {
    return (
        <Section title={title} description={description}>
            {rows.length === 0 ? (
                <p className="type-small text-muted-foreground">{empty}</p>
            ) : (
                <ul className={cn(card, 'divide-y')}>
                    {rows.map((row) => (
                        <li
                            key={row.key}
                            className="relative flex items-center gap-3 px-4 py-2 type-small tabular-nums"
                        >
                            <span
                                aria-hidden="true"
                                className="absolute inset-y-1 left-0 rounded-r-sm bg-(--signal-soft)"
                                style={{
                                    width: `${Math.max(row.sharePct, 0.5)}%`,
                                }}
                            />
                            <span
                                className={cn(
                                    'relative min-w-0 flex-1 truncate',
                                    mono && row.key !== '__other'
                                        ? 'font-mono'
                                        : undefined,
                                    row.key === '__other'
                                        ? 'text-muted-foreground'
                                        : undefined,
                                )}
                                title={row.label}
                            >
                                {row.label}
                            </span>
                            <span className="relative">
                                {formatCompact(row.value)}
                            </span>
                            <span className="relative w-12 text-right text-muted-foreground">
                                {formatShare(row.sharePct)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Section>
    );
}

function SplitList({
    title,
    description,
    rows,
    total,
    services,
    onPick,
}: {
    title: string;
    description: string;
    rows: Split[];
    total: number;
    services?: Service[];
    onPick?: (id: string) => void;
}) {
    const logos = new Map((services ?? []).map((s) => [s.id, s.logo]));

    return (
        <Section title={title} description={description}>
            <ul className={cn(card, 'divide-y')}>
                {rows.map((row) => {
                    const pct = share(row.requests, total) ?? 0;
                    const content = (
                        <>
                            {logos.has(row.id) && (
                                <Logo
                                    kind={logos.get(row.id)!}
                                    name={row.name}
                                    size={32}
                                    decorative
                                />
                            )}
                            <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                                <span className="flex items-baseline gap-2">
                                    <span className="truncate type-body font-medium">
                                        {row.name}
                                        {row.removed && (
                                            <span className="font-normal text-muted-foreground">
                                                {' '}
                                                (removed)
                                            </span>
                                        )}
                                    </span>
                                    <MetaLine className="ml-auto shrink-0 type-small text-muted-foreground tabular-nums">
                                        {formatCompact(row.requests)}
                                        {formatShare(pct)}
                                        {row.errorRatePct
                                            ? `${formatShare(row.errorRatePct)} errors`
                                            : null}
                                    </MetaLine>
                                </span>
                                <span
                                    aria-hidden="true"
                                    className="h-1.5 overflow-hidden rounded-full bg-(--border)"
                                >
                                    <span
                                        className="block h-full rounded-full bg-(--signal)"
                                        style={{ width: `${pct}%` }}
                                    />
                                </span>
                            </span>
                        </>
                    );

                    return (
                        <li key={row.id}>
                            {onPick ? (
                                <button
                                    type="button"
                                    onClick={() => onPick(row.id)}
                                    className="flex w-full items-center gap-4 px-5 py-3.5 text-left hover:bg-(--hover) focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--signal)"
                                >
                                    {content}
                                </button>
                            ) : (
                                <div className="flex items-center gap-4 px-5 py-3.5">
                                    {content}
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </Section>
    );
}
