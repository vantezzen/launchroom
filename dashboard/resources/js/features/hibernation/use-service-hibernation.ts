import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { useServiceStatus } from '@/features/service-status/store';
import { requestJson } from '@/lib/http';
import { show as hibernationRoute } from '@/routes/hibernation/services';
import { statusToken } from './hibernation';

type Data = App.Data.Hibernation.ServiceHibernationData;

export function hibernationQueryKey(route: readonly string[]) {
    return ['service-hibernation', ...route];
}

/**
 * The service's hibernation (setting, checks, what its server reported).
 * Refetched when the service's live status changes (Hibernate now, a wake,
 * idle hibernation), so the Now card agrees with the panel header at once
 * instead of at the next 30 s poll.
 */
export function useServiceHibernation(
    route: readonly [string, string, string],
    enabled = true,
) {
    const [project, environment, service] = route;
    const client = useQueryClient();
    const token = statusToken(useServiceStatus(environment, service));
    const seen = useRef(token);

    useEffect(() => {
        if (seen.current === token) {
            return;
        }

        seen.current = token;

        if (enabled) {
            void client.invalidateQueries({
                queryKey: hibernationQueryKey(route),
            });
        }
    }, [token, enabled, client, route]);

    return useQuery({
        queryKey: hibernationQueryKey(route),
        queryFn: ({ signal }) =>
            requestJson<Data>(
                'get',
                hibernationRoute({ project, environment, service }).url,
                undefined,
                signal,
            ),
        enabled,
        refetchInterval: 30_000,
    });
}
