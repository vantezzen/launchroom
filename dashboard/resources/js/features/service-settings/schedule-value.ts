import { isValidTimeZone, normalizeCron, parseCron } from './cron';

/**
 * When a cron job runs: a cron expression, `null` to run continuously, or
 * `undefined` while nobody has chosen yet (the form can't be sent then).
 */
export type ScheduleValue = string | null | undefined;

/** The viewer's zone, as the default for a new schedule. */
export function browserZone(): string {
    try {
        const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;

        return zone && isValidTimeZone(zone) ? zone : 'UTC';
    } catch {
        return 'UTC';
    }
}

export const zoneLabel = (zone: string) => zone.replace(/_/g, ' ');

/** Why the schedule can't be saved yet, or null. */
export function scheduleProblem(value: ScheduleValue): string | null {
    if (value === undefined) {
        return 'Choose when it runs.';
    }

    if (value === null) {
        return null;
    }

    const parsed = parseCron(normalizeCron(value));

    return 'error' in parsed ? parsed.error : null;
}

/** The schedule as the server takes it (AddServiceData.schedule); null runs continuously. */
export function scheduleInput(
    value: ScheduleValue,
    timeZone: string = browserZone(),
): App.Data.Services.ScheduleSettings | null {
    return typeof value === 'string'
        ? {
              cron: normalizeCron(value),
              timeZone,
              timeoutSeconds: null,
              request: null,
          }
        : null;
}
