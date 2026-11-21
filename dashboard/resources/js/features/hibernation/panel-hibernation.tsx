import { Moon } from 'lucide-react';
import { useServiceHibernation } from './use-service-hibernation';
import { HibernationStrip } from './hibernation-strip';
import { idleLabel, wakesLine } from './hibernation';

/**
 * The service panel's Hibernation row (docs/24 §13.4): when it hibernates,
 * the last 24 hours as a strip and how its wakes went. Only for services
 * in a hibernation group.
 */
export function PanelHibernation({
    route,
}: {
    route: readonly [string, string, string];
}) {
    const { data } = useServiceHibernation(route);
    const status = data?.status ?? null;

    if (!data || !status) {
        return null;
    }

    const idle = data.preview?.idleMinutes ?? data.idleMinutes;
    const wakes = wakesLine(status);

    return (
        <div className="flex items-start gap-2 rounded-lg bg-muted px-3 py-2.5 type-small text-muted-foreground">
            <Moon aria-hidden="true" className="mt-0.5 size-3.5 shrink-0" />
            <div className="flex min-w-0 flex-1 flex-col gap-2">
                <p>
                    <span className="text-foreground">
                        Hibernates after {idleLabel(idle)} without requests.
                    </span>
                    {wakes && ` ${wakes}`}
                </p>
                <HibernationStrip history={status.history} />
            </div>
        </div>
    );
}
