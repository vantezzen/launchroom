import {
    errorAmong,
    failedStepErrors,
    groupBySection,
    lastAppOutput,
    normalizeLine,
    plain,
    withLoggedSteps,
} from '@/features/logs/step-log';
import type { TimelineStep } from '@/features/logs/log-viewer';
import { formatDuration } from '@/lib/format';
import { stepRows } from './steps';

type Detail = App.Data.Deployments.DeploymentDetailData;

export type QuotedLine = { number: number; text: string };

export type FailureExcerpt = {
    errorLine: number | null;
    excerpt: QuotedLine[];
    /** The excerpt is what the app printed last, not lines around an error. */
    fromApp: boolean;
};

/** Lines of the app's own output the failure card quotes. */
const OUTPUT_LINES = 6;

/** Failure classes where the new version's containers started. */
const APP_RAN = new Set<App.Enums.DeploymentFailureClass>([
    'runtime_error',
    'port_mismatch',
    'health_timeout',
]);

/** A deployment's steps as the log viewer draws them. */
export function timelineSteps(detail: Detail): TimelineStep[] {
    // Running steps tick in their own header (Elapsed): the page itself
    // doesn't re-render every second.
    return stepRows(detail).map((row) => ({
        section: row.section,
        status: row.status,
        duration: formatDuration(row.seconds),
        startedAt: row.startedAt,
        finishedAt: row.finishedAt,
        // The failure card explains it: the error shows once (D118).
        message:
            row.status === 'failed' && detail.failureExplanation
                ? null
                : row.message,
    }));
}

/**
 * The lines that say why a deployment failed: what the new version printed
 * last when it ran and stopped or never answered (wherever that was
 * stored), else the first error of the failed step with a line of context
 * on each side.
 */
export function failureExcerpt(
    detail: Detail,
    lines: App.Data.Deployments.LogLineData[],
    timeline: TimelineStep[] = timelineSteps(detail),
    live = false,
): FailureExcerpt {
    const bySection = groupBySection(lines.map(normalizeLine));
    const errors = failedStepErrors(
        withLoggedSteps(timeline, bySection, live),
        bySection,
    );
    const output =
        detail.failure !== null &&
        APP_RAN.has(detail.failure.class) &&
        errors.section !== 'build' &&
        errors.section !== 'release'
            ? lastAppOutput(lines, OUTPUT_LINES)
            : [];

    if (output.length > 0) {
        return {
            errorLine: errorAmong(output),
            excerpt: output.map((line) => ({
                number: line.number,
                text: plain(line),
            })),
            fromApp: true,
        };
    }

    const section = errors.section ? (bySection.get(errors.section) ?? []) : [];
    const at = section.findIndex((line) => line.number === errors.first);

    return {
        errorLine: errors.first,
        excerpt:
            at === -1
                ? []
                : section.slice(Math.max(0, at - 1), at + 2).map((line) => ({
                      number: line.number,
                      text: plain(line),
                  })),
        fromApp: false,
    };
}
