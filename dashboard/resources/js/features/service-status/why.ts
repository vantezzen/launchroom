import { relativeTime } from '@/lib/format';
import { runsWithoutStorage } from './live-status';

type ServiceStatus = App.Data.Canvas.NodeStatusData;

export type ServiceWhy = {
    title: string;
    /** One or two plain sentences: what happened and what to do. */
    sentence: string;
    /** The problem is the server, not the service: "Open servers" helps. */
    server: boolean;
};

/** "2 hours ago", "a moment ago" under a minute. */
function ago(since: string | null, now: number): string | null {
    if (since === null) {
        return null;
    }

    return now - Date.parse(since) < 60_000
        ? 'a moment ago'
        : relativeTime(since, now);
}

/**
 * Why a service needs attention, in plain words (D118, "See why"): the status
 * and its cause from the one status derivation (D108) as a title and a
 * sentence, before any log line. Null for a service that doesn't need
 * you, and for a failed deploy (its deployment page explains it).
 */
export function serviceWhy(
    status: ServiceStatus,
    name: string,
    now: number = Date.now(),
): ServiceWhy | null {
    const when = ago(status.since, now);
    const cause = status.cause;

    // It runs, but its storage doesn't let it read or write.
    if (runsWithoutStorage(status)) {
        return {
            title: `${name} can’t use its data`,
            sentence: `It runs, but ${cause}.${status.detail ? ` ${status.detail}` : ''}`,
            server: false,
        };
    }

    switch (status.reason) {
        case 'crashed':
            return {
                title: `${name} crashed`,
                sentence: `It stopped with an error${cause && cause !== 'exited' ? `: ${cause}` : ''}${when ? ` ${when}` : ''}. Restart it, and check its logs for what it printed last.`,
                server: false,
            };
        case 'not_running':
            if (cause?.startsWith('sent to ')) {
                const server = cause.slice('sent to '.length);

                return {
                    title: `${server} hasn’t started ${name}`,
                    sentence: `launchroom sent it to ${server}${when ? ` ${when}` : ''}, and it isn’t running yet. Check the server, or start it again.`,
                    server: true,
                };
            }

            if (cause === 'exited') {
                return {
                    title: `${name} stopped by itself`,
                    sentence: `Its process ended${when ? ` ${when}` : ''}, so nothing answers requests. Start it again, and check its logs if it keeps stopping.`,
                    server: false,
                };
            }

            return {
                title: `${name} isn’t running`,
                sentence: `${cause ? `${cause.charAt(0).toUpperCase()}${cause.slice(1)}. ` : ''}Start it to run it again.`,
                server: false,
            };
        case 'unhealthy':
            return {
                title: `${name} fails its health check`,
                sentence:
                    'It runs, but the page launchroom checks doesn’t answer as it should, so visitors may get errors. Its logs usually say why.',
                server: false,
            };
        case 'server_down':
            return {
                title: 'Its server is offline',
                sentence: `${cause ?? 'Its server is offline'}, so ${name} isn’t running. It starts again when the server is back.`,
                server: true,
            };
        case 'server_unreachable':
            return {
                title: 'Its server isn’t reporting',
                sentence: `${name} probably still runs, but launchroom can’t see it${cause ? `: ${cause}` : ''}. Check the server.`,
                server: true,
            };
        case 'degraded':
            return {
                title: `${name} runs fewer copies than it should`,
                sentence:
                    'No server has room for every replica, so some aren’t running. Free memory on a server or add one.',
                server: true,
            };
        case 'wake_refused':
            return {
                title: `${name} can’t wake up`,
                sentence:
                    'Its server is short on memory, so launchroom left it asleep. Wake it anyway, or free memory on the server.',
                server: true,
            };
        case 'waiting_for_storage':
            return {
                title: `${name} waits for its storage`,
                sentence: status.detail ?? 'Its storage can’t be used.',
                server: false,
            };
        case 'paused':
            return {
                title: `${name} is paused`,
                sentence: `${status.detail ?? 'An import or restore holds it'}. It starts again when that ends.`,
                server: false,
            };
        default:
            return null;
    }
}
