import type { ReactNode } from 'react';
import { CronRuns } from '@/features/service-panel/cron-runs';
import {
    RequestRunOutcome,
    RunNowView,
} from '@/features/service-settings/run-now-card';
import { ScheduleSection } from '@/features/service-settings/schedule-section';
import type { SettingsContext } from '@/features/service-settings/settings-context';

/**
 * D139: a cron that requests a path on its app. Settings → Schedule with
 * "Request a path" (with CRON_SECRET, and for an app that has none yet),
 * its Run now card (ready, requesting, answered 200, answered 500 with the
 * start of the answer, no answer) and its recent runs in the panel. Sample
 * data; nothing posts.
 */

export const title = 'Cron: request a path';

const ROUTE = ['prj_gallery', 'env_gallery', 'svc_gallery'] as const;

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

const node = {
    id: 'svc_gallery',
    name: 'cleanup',
    slug: 'cleanup',
    kind: 'cron',
    subtitle: 'Cron of web',
    logo: 'cron',
    capabilities: { web: false, listens: false, built: false, stateful: false },
    status: { deploymentId: 'dpl_gallery' },
} as unknown as App.Data.Canvas.CanvasNodeData;

function context(
    hasCronSecret: boolean,
    request: App.Data.Services.CronRequest,
): SettingsContext {
    return {
        route: [...ROUTE],
        node,
        settings: {
            deploy: {
                schedule: {
                    cron: '0 * * * *',
                    timeZone: 'Europe/Berlin',
                    timeoutSeconds: 300,
                    request,
                },
            },
            cronApp: { name: 'web', serviceId: 'svc_web', hasCronSecret },
        } as unknown as App.Data.Canvas.ServiceSettingsData,
        canUpdate: true,
        canDelete: true,
        canRun: true,
    };
}

const withSecret = context(true, {
    method: 'GET',
    path: '/api/cron/cleanup',
    headers: [{ name: 'Authorization', value: 'Bearer ${CRON_SECRET}' }],
});

const missingSecret = context(false, {
    method: 'POST',
    path: '/api/cron/digest?send=1',
    headers: [
        { name: 'X-Region', value: 'eu' },
        { name: 'Authorization', value: 'Bearer ${CRON_SECRET}' },
    ],
});

const base: App.Data.Services.CronRunData = {
    startedAt: minutesAgo(2),
    finishedAt: minutesAgo(2),
    exitCode: null,
    oomKilled: false,
    running: false,
    failed: false,
    exitMeaning: null,
    timedOut: false,
    manual: true,
    commandRunId: null,
    statusCode: 200,
    durationMs: 140,
    response: '{"deleted":12}',
    requestError: null,
    taskId: 'tsk_gallery',
};

const history: App.Data.Services.CronRunData[] = [
    base,
    {
        ...base,
        manual: false,
        startedAt: minutesAgo(62),
        finishedAt: minutesAgo(62),
        failed: true,
        statusCode: 500,
        durationMs: 2300,
        exitMeaning: 'the app answered 500',
        response: 'Internal Server Error: relation "sessions" does not exist',
    },
    {
        ...base,
        manual: false,
        startedAt: minutesAgo(122),
        finishedAt: minutesAgo(122),
        failed: true,
        statusCode: null,
        durationMs: 3,
        response: null,
        requestError: 'the app has no running copy on this server',
        exitMeaning: 'the app has no running copy on this server',
    },
];

const noop = () => {};

function State({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="@container/settings min-w-0 rounded-2xl border bg-background p-5">
                <div className="@container/page min-w-0">{children}</div>
            </div>
        </div>
    );
}

function View({
    run,
    busy = false,
}: {
    run?: App.Data.Services.CronRunData | null;
    busy?: boolean;
}) {
    return (
        <RunNowView
            canRun
            live
            timeoutSeconds={300}
            busy={busy}
            error={null}
            onRun={noop}
            commandsHref=""
            request="GET /api/cron/cleanup"
            appName="web"
            outcome={() => run !== undefined && <RequestRunOutcome run={run} />}
        />
    );
}

export function RequestCronStates() {
    return (
        <div className="grid gap-8">
            <State label="Settings → Schedule: request a path with CRON_SECRET">
                <ScheduleSection context={withSecret} />
            </State>
            <State label="The app has no CRON_SECRET yet, one more header">
                <ScheduleSection context={missingSecret} />
            </State>
            <State label="Run now: ready">
                <View />
            </State>
            <State label="Run now: requesting">
                <View busy run={null} />
            </State>
            <State label="Run now: the app answered 200">
                <View run={base} />
            </State>
            <State label="Run now: the app answered 500">
                <View run={history[1]} />
            </State>
            <State label="Run now: no answer">
                <View run={history[2]} />
            </State>
            <State label="Recent runs in the panel">
                <CronRuns runs={history} />
            </State>
        </div>
    );
}

export default RequestCronStates;
