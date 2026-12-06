import type { ReactNode } from 'react';
import type { Run } from '@/features/commands/api';
import { CronRuns } from '@/features/service-panel/cron-runs';
import {
    RunNowView,
    RunOutcome,
} from '@/features/service-settings/run-now-card';

/**
 * W12 (D131): a cron's Run now card (ready, running, succeeded, timed out,
 * not deployed yet, no permission) and its recent runs with a Run now and a
 * run that ran past its timeout. Sample data; Run now does nothing here.
 */

export const title = 'Cron: Run now and timeouts';

const minutesAgo = (minutes: number): string =>
    new Date(Date.now() - minutes * 60_000).toISOString();

function run(patch: Partial<Run>): Run {
    return {
        id: 'run_cron_demo',
        status: 'succeeded',
        finished: true,
        argv: ['php', 'artisan', 'schedule:run'],
        name: null,
        exitCode: 0,
        error: null,
        timeoutSeconds: 3600,
        outputTruncated: false,
        service: 'svc_cron',
        environment: 'env_production',
        deployment: 'dpl_demo',
        server: 'fra-1',
        ranBy: 'Ana Weber',
        viaApi: false,
        cancelledBy: null,
        createdAt: minutesAgo(2),
        startedAt: minutesAgo(2),
        finishedAt: minutesAgo(1.9),
        durationMs: 6200,
        ...patch,
    };
}

const noop = () => {};

function Card({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="type-label text-muted-foreground">{label}</p>
            <div className="@container/settings min-w-0">{children}</div>
        </div>
    );
}

function View({
    outcome,
    ...props
}: Omit<Partial<Parameters<typeof RunNowView>[0]>, 'outcome'> & {
    outcome?: Run;
}) {
    return (
        <RunNowView
            canRun
            live
            timeoutSeconds={1800}
            busy={false}
            error={null}
            onRun={noop}
            commandsHref="#"
            outcome={(href) =>
                outcome && <RunOutcome run={outcome} commandsHref={href} />
            }
            {...props}
        />
    );
}

const noRequest = {
    statusCode: null,
    durationMs: null,
    response: null,
    requestError: null,
    taskId: null,
};

const history: App.Data.Services.CronRunData[] = [
    {
        startedAt: minutesAgo(2),
        finishedAt: minutesAgo(1.9),
        exitCode: 0,
        oomKilled: false,
        running: false,
        failed: false,
        exitMeaning: null,
        timedOut: false,
        manual: true,
        commandRunId: 'run_cron_demo',
        ...noRequest,
    },
    {
        startedAt: minutesAgo(65),
        finishedAt: minutesAgo(35),
        exitCode: null,
        oomKilled: false,
        running: false,
        failed: true,
        exitMeaning: 'it ran past its timeout',
        timedOut: true,
        manual: false,
        commandRunId: null,
        ...noRequest,
    },
    {
        startedAt: minutesAgo(125),
        finishedAt: minutesAgo(124),
        exitCode: 0,
        oomKilled: false,
        running: false,
        failed: false,
        exitMeaning: null,
        timedOut: false,
        manual: false,
        commandRunId: null,
        ...noRequest,
    },
];

export function W12CronStates() {
    return (
        <div className="grid gap-8">
            <Card label="Run now: ready (timeout 30 minutes)">
                <View />
            </Card>
            <Card label="Run now: running">
                <View
                    busy
                    outcome={run({
                        status: 'running',
                        finished: false,
                        finishedAt: null,
                        durationMs: null,
                        exitCode: null,
                    })}
                />
            </Card>
            <Card label="Run now: succeeded">
                <View outcome={run({})} />
            </Card>
            <Card label="Run now: stopped after its timeout">
                <View
                    outcome={run({
                        status: 'timed_out',
                        exitCode: null,
                        timeoutSeconds: 1800,
                        durationMs: 1_800_000,
                    })}
                />
            </Card>
            <Card label="Run now: not deployed yet">
                <View live={false} />
            </Card>
            <Card label="Run now: role without commands, no timeout set">
                <View canRun={false} timeoutSeconds={null} />
            </Card>
            <Card label="Recent runs in the panel">
                <CronRuns runs={history} />
            </Card>
        </div>
    );
}

export default W12CronStates;
