import { compactAge, relativeTime, shortAge } from '@/lib/format';
import { vocabulary } from '@/lib/vocabulary';

export type LiveStatus = App.Data.Canvas.EnvironmentLiveStatusData;
export type ServiceLiveStatus = App.Data.Canvas.ServiceLiveStatusData;
export type ServiceStatus = App.Data.Canvas.NodeStatusData;

/**
 * The snapshot to keep (D108): an older one never replaces a newer one,
 * however late it arrives. `version` is the server's clock before it read.
 */
export function newer(
    current: LiveStatus | undefined,
    next: LiveStatus,
): LiveStatus {
    if (
        current === undefined ||
        current.environmentId !== next.environmentId ||
        next.version >= current.version
    ) {
        return next;
    }

    return current;
}

/** One service's status in the snapshot, or null when it isn't in it (yet). */
export function statusOf(
    snapshot: LiveStatus | undefined,
    serviceId: string,
): ServiceStatus | null {
    return (
        snapshot?.services.find((entry) => entry.serviceId === serviceId)
            ?.status ?? null
    );
}

/**
 * Canvas nodes with the snapshot's statuses: page props bring the nodes,
 * the store their current status. The same array when nothing differs.
 */
export function withLiveStatuses<
    T extends { id: string; status: ServiceStatus },
>(nodes: T[], snapshot: LiveStatus | undefined): T[] {
    if (snapshot === undefined) {
        return nodes;
    }

    let changed = false;
    const next = nodes.map((node) => {
        const status = statusOf(snapshot, node.id);

        if (status === null || status === node.status) {
            return node;
        }

        changed = true;

        return { ...node, status };
    });

    return changed ? next : nodes;
}

/**
 * The status an action is about to cause, before the server says so (an
 * optimistic Stop, Start, Restart or Redeploy). Words and tone come from
 * the PHP enum; `label` only where the server words it by step too.
 */
export function optimisticStatus(
    reason: App.Enums.NodeStatusReason,
    label?: string,
    now: Date = new Date(),
): ServiceStatus {
    const word = vocabulary.NodeStatusReason[reason];

    return {
        state: word.tone,
        reason,
        label: label ?? word.label,
        since: now.toISOString(),
        deploymentId: null,
        detail: null,
        cause: null,
        remedy: null,
        storageId: null,
    };
}

/**
 * The snapshot with one service's status replaced. Its version stays, so
 * the next snapshot from the server replaces it.
 */
export function withStatus(
    snapshot: LiveStatus,
    serviceId: string,
    status: ServiceStatus,
): LiveStatus {
    return {
        ...snapshot,
        services: snapshot.services.map((entry) =>
            entry.serviceId === serviceId
                ? {
                      ...entry,
                      status: {
                          ...status,
                          deploymentId: entry.status.deploymentId,
                      },
                      problem:
                          status.state === 'failed' ||
                          status.state === 'warning'
                              ? entry.problem
                              : null,
                  }
                : entry,
        ),
    };
}

const URGENCY: Partial<Record<App.Enums.StatusTone, number>> = {
    failed: 2,
    warning: 1,
};

/** The services that need the user, most urgent first (stable within a tone). */
export function problems(
    snapshot: LiveStatus | undefined,
): ServiceLiveStatus[] {
    return (snapshot?.services ?? [])
        .filter((entry) => entry.problem !== null)
        .map((entry, index) => ({ entry, index }))
        .sort(
            (a, b) =>
                (URGENCY[b.entry.status.state] ?? 0) -
                    (URGENCY[a.entry.status.state] ?? 0) || a.index - b.index,
        )
        .map(({ entry }) => entry);
}

/**
 * The quiet words after a status: why and since when ("exited 2h ago",
 * "ran out of memory 5m ago"), or only the age ("3d") when nothing needs
 * explaining.
 */
export function statusDetail(
    status: ServiceStatus,
    now: number = Date.now(),
): string | null {
    // "since 14:02" (docs/24 §13.3): when it went to sleep, not how long ago.
    if (status.reason === 'hibernating' && status.since) {
        return `since ${hibernatingSince(status.since, now)}`;
    }

    // "woke 3s ago" for a minute after a wake (docs/24 §13.3).
    if (status.cause === 'woke' && status.since) {
        const seconds = Math.max(
            1,
            Math.round((now - Date.parse(status.since)) / 1000),
        );

        return seconds < 60
            ? `woke ${seconds}s ago`
            : `woke ${shortAge(status.since, now)}`;
    }

    if (status.cause) {
        const age = status.since ? shortAge(status.since, now) : null;

        return age && age !== 'now' ? `${status.cause} ${age}` : status.cause;
    }

    return status.since ? compactAge(status.since, now) : null;
}

/** It runs, but the storage its data is on doesn't answer or isn't there (D170). */
export function runsWithoutStorage(status: ServiceStatus): boolean {
    return (
        status.state === 'warning' &&
        status.storageId !== null &&
        (status.reason === 'running' || status.reason === 'live')
    );
}

/**
 * The service's status when its live deployment isn't serving, else null:
 * then a deployment row must not say "Live" (D108). Which statuses those
 * are is NodeStatusReason::isNotServing().
 */
export function notServing(status: ServiceStatus | null): ServiceStatus | null {
    return status !== null &&
        vocabulary.NodeStatusReason[status.reason].isNotServing
        ? status
        : null;
}

/**
 * What the live deployment's row says instead of "Live": a status that
 * isn't serving, or hibernation (D115: "Hibernating", "Waking up").
 */
export function liveDeploymentStatus(
    status: ServiceStatus | null,
): ServiceStatus | null {
    return (
        notServing(status) ??
        (status !== null &&
        (status.reason === 'hibernating' || status.reason === 'waking')
            ? status
            : null)
    );
}

/**
 * "Live deployment, not running: exited 2 hours ago." for the current
 * deployment card of a service that should run but doesn't; "Live
 * deployment, hibernating since 14:02. Wakes on the next request." for one
 * that hibernates (docs/24 §13.4).
 */
export function notServingSentence(
    status: ServiceStatus,
    now: number = Date.now(),
): string {
    if (status.reason === 'hibernating') {
        const since = status.since
            ? ` since ${hibernatingSince(status.since, now)}`
            : '';

        return `Live deployment, hibernating${since}. Wakes on the next request.`;
    }

    if (status.reason === 'waking') {
        return 'Live deployment, waking up.';
    }

    const word = status.label.charAt(0).toLowerCase() + status.label.slice(1);
    const age =
        status.cause && status.since ? ` ${ago(status.since, now)}` : '';
    const cause = status.cause ? `: ${status.cause}${age}` : '';

    return `Live deployment, ${word}${cause}.`;
}

/** "2 hours ago"; "a moment ago" under a minute or for a server clock ahead of this one. */
function ago(iso: string, now: number): string {
    return now - Date.parse(iso) < 60_000
        ? 'a moment ago'
        : relativeTime(iso, now);
}

/**
 * Whether the store already says "is live" is wrong for this deployment:
 * its service, running this deployment, is stopped or doesn't serve. A
 * status about an older deployment says nothing yet (its snapshot predates
 * the event), so it never silences a fresh outcome.
 */
export function contradictsLive(
    status: ServiceStatus | null,
    deploymentId: string,
): boolean {
    return (
        status !== null &&
        status.deploymentId === deploymentId &&
        (notServing(status) !== null || status.reason === 'stopped')
    );
}

/** "14:02" today, "21 Nov" before. */
export function hibernatingSince(
    iso: string,
    now: number = Date.now(),
): string {
    const date = new Date(iso);

    return date.toDateString() === new Date(now).toDateString()
        ? date.toLocaleTimeString('en-GB', {
              hour: '2-digit',
              minute: '2-digit',
          })
        : date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
}
