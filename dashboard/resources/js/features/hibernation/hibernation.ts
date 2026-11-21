import { relativeTime } from '@/lib/format';

/**
 * Hibernation's words and shapes on the client (D115, docs/24 §13). Pure,
 * for tests: the server sends the facts (App\Data\Hibernation), these
 * turn them into the sentences and the 24 h strip.
 */

export type HibernationStatus = App.Data.Hibernation.HibernationStatusData;
export type HibernationMode = App.Enums.Hibernation.HibernationMode;
export type Eligibility = App.Data.Hibernation.HibernationEligibilityData;

/** "30 minutes", "1 hour", "24 hours" (App\Support\Hibernation\WakeDuration::idle). */
export function idleLabel(minutes: number): string {
    if (minutes % 60 === 0) {
        const hours = minutes / 60;

        return hours === 1 ? '1 hour' : `${hours} hours`;
    }

    return minutes === 1 ? '1 minute' : `${minutes} minutes`;
}

/** "30 min", "1 h", "24 h" for selects. */
export function idleShort(minutes: number): string {
    return minutes % 60 === 0 ? `${minutes / 60} h` : `${minutes} min`;
}

/** "180 MB", "1.2 GB" (App\Support\Hibernation\FreedMemory::amount). */
export function memoryAmount(mb: number): string {
    if (mb >= 1000) {
        const gb = Math.round((mb / 1024) * 10) / 10;

        return `${Number.isInteger(gb) ? gb : gb.toFixed(1)} GB`;
    }

    return `${Math.max(10, Math.round(mb / 10) * 10)} MB`;
}

/** "about 180 MB". */
export function memoryText(mb: number): string {
    return `about ${memoryAmount(mb)}`;
}

/** "0.4 s", "12 s", "2 min" (App\Support\Hibernation\WakeDuration::text). */
export function readyText(ms: number): string {
    if (ms < 10_000) {
        const seconds = Math.max(0.1, Math.round(ms / 100) / 10);

        return `${Number.isInteger(seconds) ? seconds : seconds.toFixed(1)} s`;
    }

    if (ms < 120_000) {
        return `${Math.round(ms / 1000)} s`;
    }

    return `${Math.round(ms / 60_000)} min`;
}

/** "14:02" today, else "21 Nov 14:02". */
export function clockTime(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);
    const time = date.toLocaleTimeString('en-GB', {
        hour: '2-digit',
        minute: '2-digit',
    });

    return date.toDateString() === now.toDateString()
        ? time
        : `${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })} ${time}`;
}

/** The toast after turning it on (docs/24 §2.3). */
export function turnedOnToast(name: string, idleMinutes: number): string {
    return `Hibernation is on. ${name} hibernates after ${idleLabel(idleMinutes)} without requests.`;
}

/**
 * The status line under the setting (docs/24 §13.1): "Hibernates after 30
 * minutes without requests. Last woke 3 hours ago, ready in 0.4 s."
 */
export function statusLine(
    idleMinutes: number,
    status: HibernationStatus | null,
    now: number = Date.now(),
): string {
    const first = `Hibernates after ${idleLabel(idleMinutes)} without requests.`;
    const wake = status?.lastWake;

    if (!wake || wake.outcome !== 'ready') {
        return first;
    }

    const ready =
        wake.readyMs !== null ? `, ready in ${readyText(wake.readyMs)}` : '';

    return `${first} Last woke ${relativeTime(wake.at, now)}${ready}.`;
}

/**
 * What the group is doing now, as a word and a sentence for the status row.
 */
export function stateSummary(
    status: HibernationStatus,
    name: string,
    now: Date = new Date(),
): { word: string; tone: App.Enums.StatusTone; moon: boolean; line: string } {
    switch (status.state) {
        case 'asleep':
        case 'hibernating':
            if (status.refusedNeedMb !== null) {
                return {
                    word: 'Can’t wake',
                    tone: 'warning',
                    moon: false,
                    line: `Not enough free memory: ${name} needs ${memoryText(status.refusedNeedMb)}, the server has ${memoryAmount(status.refusedAvailableMb ?? 0)}.`,
                };
            }

            return {
                word: 'Hibernating',
                tone: 'idle',
                moon: true,
                line:
                    `Since ${clockTime(status.since, now)}.` +
                    (status.freedMb > 0
                        ? ` Frees ${memoryText(status.freedMb)} on ${status.server}.`
                        : ''),
            };
        case 'waking':
            return {
                word: 'Waking up',
                tone: 'progress',
                moon: false,
                line: `Started ${relativeTime(status.since, now.getTime())}.`,
            };
        default:
            return {
                word: 'Awake',
                tone: 'active',
                moon: false,
                line:
                    status.holdText ??
                    (status.hibernatesAt
                        ? `Hibernates at ${clockTime(status.hibernatesAt, now)} without another request.`
                        : 'Hibernates once nobody uses it.'),
            };
    }
}

/** "Woke 4 times today, ready in 0.4 s on average." */
export function wakesLine(status: HibernationStatus): string | null {
    if (status.wakesToday === 0) {
        return null;
    }

    const times =
        status.wakesToday === 1 ? 'once' : `${status.wakesToday} times`;
    const ready =
        status.averageReadyMs !== null
            ? `, ready in ${readyText(status.averageReadyMs)} on average`
            : '';

    return `Woke ${times} today${ready}.`;
}

export type StripSegment = {
    /** Percent from the left. */
    left: number;
    width: number;
    asleep: boolean;
    from: string;
    to: string;
};

/** The 24 h strip's segments as percentages of the window. */
export function stripSegments(
    history: App.Data.Hibernation.HibernationSpanData[],
): StripSegment[] {
    if (history.length === 0) {
        return [];
    }

    const start = Date.parse(history[0].from);
    const end = Date.parse(history[history.length - 1].to);
    const total = Math.max(1, end - start);

    return history.map((span) => ({
        left: ((Date.parse(span.from) - start) / total) * 100,
        width: Math.max(
            0.4,
            ((Date.parse(span.to) - Date.parse(span.from)) / total) * 100,
        ),
        asleep: span.asleep,
        from: span.from,
        to: span.to,
    }));
}

export type CheckRow = {
    key: string;
    label: string;
    /** true passes, false blocks, null can't be told yet; `warning` never blocks. */
    state: 'ok' | 'blocked' | 'unknown' | 'warning' | 'info';
    text: string;
    fix: App.Enums.Hibernation.HibernationFix | null;
};

const CHECK_LABEL: Record<string, string> = {
    domain: 'Domain',
    server: 'Server',
    network: 'Private network',
};

/**
 * The checks as rows (docs/24 §13.1): domain, server and private network
 * from the server; start time and scheduled jobs for the chosen mode;
 * warnings and the uptime monitor hint last.
 */
export function checkRows(
    eligibility: Eligibility,
    mode: HibernationMode,
): CheckRow[] {
    const rows: CheckRow[] = eligibility.checks.map((check) => ({
        key: check.kind,
        label: CHECK_LABEL[check.kind] ?? check.kind,
        state: check.ok === null ? 'unknown' : check.ok ? 'ok' : 'blocked',
        text: check.text,
        fix: check.reason?.fix ?? null,
    }));

    const option = eligibility.modes.find(
        (candidate) =>
            candidate.mode === (mode === 'off' ? 'wake_screen' : mode),
    );

    rows.push({
        key: 'start',
        label: 'Start time',
        state:
            eligibility.startMs === null
                ? 'unknown'
                : option && !option.available
                  ? 'blocked'
                  : option?.note
                    ? 'warning'
                    : 'ok',
        text:
            eligibility.startMs === null
                ? 'Not measured yet. launchroom measures the next start.'
                : (option?.reason ??
                  option?.note ??
                  `Ready about ${readyText(eligibility.startMs)} after a start.`),
        fix: option && !option.available ? 'health_check' : null,
    });

    const scheduler = eligibility.scheduler;

    rows.push({
        key: 'scheduler',
        label: 'Scheduled jobs',
        state: !scheduler
            ? 'ok'
            : scheduler.acknowledged
              ? 'warning'
              : 'blocked',
        text: !scheduler
            ? 'No scheduler found in its build.'
            : scheduler.acknowledged
              ? `${scheduler.text} Confirmed${scheduler.acknowledgedBy ? ` by ${scheduler.acknowledgedBy}` : ''}: they can wait.`
              : scheduler.text,
        fix: scheduler && !scheduler.acknowledged ? 'confirm' : null,
    });

    eligibility.warnings.forEach((text, index) =>
        rows.push({
            key: `warning-${index}`,
            label: text.includes('volume') ? 'Files' : 'Connections',
            state: 'warning',
            text,
            fix: null,
        }),
    );

    if (eligibility.monitorHint) {
        rows.push({
            key: 'monitor',
            label: 'Uptime monitors',
            state: 'info',
            text: eligibility.monitorHint,
            fix: null,
        });
    }

    return rows;
}

/**
 * Why a mode card can't be chosen: the first general reason, else the
 * mode's own (a slow start). Null when it can.
 */
export function modeBlocked(
    eligibility: Eligibility,
    mode: HibernationMode,
): string | null {
    if (mode === 'off') {
        return null;
    }

    if (eligibility.general) {
        return eligibility.general.text;
    }

    const option = eligibility.modes.find(
        (candidate) => candidate.mode === mode,
    );

    return option && !option.available
        ? (option.reason ?? 'Not possible now.')
        : null;
}

/** The "On, requests wait" line: "Every request waits until web is up, about 0.4 s." */
export function holdDescription(name: string, startMs: number | null): string {
    return startMs === null
        ? `Every request waits until ${name} is up. Not measured yet.`
        : `Every request waits until ${name} is up, about ${readyText(startMs)}.`;
}

/**
 * What in a live status means the hibernation data changed too: the
 * reason (Hibernating, Waking up, Live …) and since when.
 */
export function statusToken(
    status: App.Data.Canvas.NodeStatusData | null,
): string {
    return `${status?.reason ?? ''}|${status?.since ?? ''}`;
}
