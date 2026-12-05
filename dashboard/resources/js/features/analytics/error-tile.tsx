import type { ReactNode } from 'react';
import { StatTile } from '@/components/charts/stat-tile';
import type { StatDelta } from '@/components/charts/stat-tile';
import { errorFigure } from '@/features/analytics/shape';
import { delta, enoughRequests } from '@/features/metrics/format';
import { formatCompact } from '@/lib/format';

/**
 * Server or client errors as a tile (D125): the share of requests and its
 * change from MIN_REQUESTS requests on, the count out of the requests
 * below that, with "Too few requests to compare" instead of a delta.
 */
export function ErrorTile({
    label,
    errors,
    requests,
    delta: change,
    what,
    action,
}: {
    label: string;
    errors: number;
    requests: number;
    delta?: StatDelta;
    /** What the responses were, after the count ("not found, not allowed and similar"). */
    what: string;
    action?: ReactNode;
}) {
    const figure = errorFigure(errors, requests);

    return (
        <StatTile
            label={label}
            value={figure.value}
            unit={figure.unit}
            delta={figure.enough ? change : undefined}
            hint={
                figure.enough
                    ? `${formatCompact(errors)} ${errors === 1 ? 'response' : 'responses'} ${what}`
                    : 'Too few requests to compare'
            }
            action={action}
        />
    );
}

/** The requests' change, only against a period with enough requests (D125). */
export function requestsDelta(
    requests: number,
    previous: number | null,
): StatDelta | undefined {
    return enoughRequests(previous) ? delta(requests, previous) : undefined;
}
