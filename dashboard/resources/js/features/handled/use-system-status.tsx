import { usePage } from '@inertiajs/react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { ChannelEvents } from '@/components/channel-events';
import { requestJson } from '@/lib/http';
import { channelName } from '@/lib/realtime';
import { data as dataRoute, status as statusRoute } from '@/routes/handled';

export type SystemStatus = App.Data.Systems.SystemStatusData;
export type HandledView = App.Data.Systems.HandledForYouData;

/** The badge refetches this often while the tab is visible. */
const POLL_MS = 30_000;

/** Security and backup nudges arrive in bursts. */
const NUDGE_DEBOUNCE_MS = 1_500;

export const handledKeys = {
    all: ['handled'] as const,
    status: (team: string | null) => ['handled', 'status', team] as const,
    view: (team: string | null) => ['handled', 'view', team] as const,
};

function useTeam(): string | null {
    return usePage().props.teams?.current?.id ?? null;
}

/**
 * "Is anything waiting for a person?" (D167, App\Queries\SystemStatus):
 * polled every 30 s while visible and refetched on the team's security
 * and backup nudges (`SystemStatusNudges`). The cache outlives
 * page visits, so the badge doesn't blink between pages.
 */
export function useSystemStatus(enabled = true) {
    const team = useTeam();

    return useQuery({
        queryKey: handledKeys.status(team),
        queryFn: ({ signal }) =>
            requestJson<SystemStatus>(
                'get',
                statusRoute().url,
                undefined,
                signal,
            ),
        enabled: enabled && team !== null,
        refetchInterval: POLL_MS,
        refetchOnWindowFocus: true,
        staleTime: 10_000,
        retry: false,
    });
}

/**
 * The Handled for you view's content, loaded while it is open; its status
 * part also refreshes the badge, so the two never disagree.
 */
export function useHandledView(open: boolean) {
    const team = useTeam();
    const client = useQueryClient();
    const query = useQuery({
        queryKey: handledKeys.view(team),
        queryFn: ({ signal }) =>
            requestJson<HandledView>('get', dataRoute().url, undefined, signal),
        enabled: open && team !== null,
        refetchInterval: open ? POLL_MS : false,
        staleTime: 5_000,
        retry: false,
    });

    useEffect(() => {
        if (query.data) {
            client.setQueryData(handledKeys.status(team), query.data.status);
        }
    }, [client, query.data, team]);

    return query;
}

/**
 * Realtime for the badge: the team channels whose nudges change the status
 * (security findings, backup runs). Server reports arrive every few
 * seconds and would refetch all the time, so servers going down or coming
 * back show within the 30 s poll. Without a socket the poll does it all.
 */
export function SystemStatusNudges() {
    const team = useTeam();
    const client = useQueryClient();
    const timer = useRef<number | null>(null);

    useEffect(
        () => () => {
            if (timer.current !== null) {
                window.clearTimeout(timer.current);
            }
        },
        [],
    );

    if (team === null) {
        return null;
    }

    const nudge = (payload: unknown) => {
        if (payload === null) {
            return; // the socket is down: the badge polls by itself
        }

        if (timer.current !== null) {
            window.clearTimeout(timer.current);
        }

        timer.current = window.setTimeout(() => {
            void client.invalidateQueries({ queryKey: handledKeys.all });
        }, NUDGE_DEBOUNCE_MS);
    };

    return (
        <>
            <ChannelEvents
                channel={channelName('security', team)}
                event="security.changed"
                pollMs={POLL_MS}
                onEvent={nudge}
            />
            <ChannelEvents
                channel={channelName('backups', team)}
                event="backups.changed"
                pollMs={POLL_MS}
                onEvent={nudge}
            />
        </>
    );
}
