import { requestJson } from '@/lib/http';
import cron from '@/routes/commands/cron';
import type { ServiceRef } from '@/features/commands/api';

export type CronRun = App.Data.Services.CronRunData;

/** One Run now of a request-path cron (D139): its task and its run so far. */
export type CronRequestRun = { task: string; run: CronRun | null };

/** Run now: the server requests the cron's path once, now. */
export function startCronRequest(ref: ServiceRef): Promise<CronRequestRun> {
    return requestJson('post', cron.run(ref).url, {});
}

export function fetchCronRequest(
    ref: ServiceRef,
    task: string,
    signal?: AbortSignal,
): Promise<CronRequestRun> {
    return requestJson(
        'get',
        cron.show({ ...ref, task }).url,
        undefined,
        signal,
    );
}

/** "HTTP 200 in 140 ms", "No answer: connection refused". */
export function requestOutcome(run: CronRun): string | null {
    if (run.running) {
        return null;
    }

    const took =
        run.durationMs === null ? '' : ` in ${formatMs(run.durationMs)}`;

    if (run.statusCode !== null) {
        return `HTTP ${run.statusCode}${took}`;
    }

    if (run.timedOut) {
        return `No answer within its timeout`;
    }

    return run.requestError ? `No answer: ${run.requestError}` : null;
}

export function formatMs(ms: number): string {
    if (ms < 1000) {
        return `${ms} ms`;
    }

    const seconds = ms / 1000;

    return seconds < 60
        ? `${seconds.toFixed(seconds < 10 ? 1 : 0)} s`
        : `${Math.round(seconds / 60)} min`;
}
