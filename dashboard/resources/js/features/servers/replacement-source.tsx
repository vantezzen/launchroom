import { pointLabel } from '@/features/backups/point-in-time';

type Item = App.Data.Servers.ReplacementPlanItemData;
type Source = App.Data.Servers.ReplacementSourceData;

/** What the service goes back to on a server that can't replay archived changes when `refusal` is set. */
export function sourceOf(item: Item, refusal?: string): Source | null {
    return refusal !== undefined && item.restore?.pointInTime === true
        ? item.fallback
        : item.restore;
}

/**
 * What a service comes back with and what is lost, before anyone confirms
 * (docs/14 §9.14).
 */
export function ReplacementSourceText({
    item,
    refusal,
    lastSeenAt = null,
}: {
    item: Item;
    /** Why the chosen server can't replay archived changes. */
    refusal?: string;
    /** When the lost server was last online, if that is known for certain. */
    lastSeenAt?: string | null;
}) {
    const source = sourceOf(item, refusal);
    const unused =
        item.archiveReason ??
        (item.restore?.pointInTime === true ? refusal : undefined);

    return (
        <>
            <span>
                {source === null
                    ? (item.reason ?? 'No backup exists: it starts empty.')
                    : `${origin(source)} ${loss(source, lastSeenAt)}`}
            </span>
            {unused != null && (
                <span>Point-in-time recovery can’t be used: {unused}</span>
            )}
        </>
    );
}

function origin(source: Source): string {
    if (source.pointInTime) {
        return source.restoresTo === null
            ? 'Newest archived change.'
            : `Newest archived change from ${pointLabel(source.restoresTo)}.`;
    }

    return source.restoresTo === null
        ? 'Latest backup.'
        : `Backup from ${pointLabel(source.restoresTo)}.`;
}

function loss(source: Source, lastSeenAt: string | null): string {
    // An archive that kept up is complete until the server last checked it,
    // also when its newest change is older. That check can be some minutes
    // older than the server's last contact.
    const complete = source.completeTo ?? source.restoresTo;
    const seconds =
        complete === null || lastSeenAt === null
            ? 0
            : (new Date(lastSeenAt).getTime() - new Date(complete).getTime()) /
              1000;

    if (source.completeTo !== null) {
        return lastSeenAt === null
            ? `Changes after ${pointLabel(source.completeTo)} are lost.`
            : seconds < 120
              ? 'Loses about the last minute before the server failed.'
              : `Loses up to the last ${duration(seconds)} before the server failed.`;
    }

    return seconds < 60
        ? 'Changes after it are lost.'
        : `Loses the last ${duration(seconds)} before the server failed.`;
}

function duration(seconds: number): string {
    const hours = seconds / 3600;

    return hours < 1
        ? `${Math.round(seconds / 60)} min`
        : hours < 48
          ? `${Math.round(hours)} h`
          : `${Math.round(hours / 24)} days`;
}
