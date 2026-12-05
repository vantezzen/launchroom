/**
 * The Scaling page's words (R4 E10). Pure, for tests.
 */

/** "1 replica", "3 replicas". */
export function replicaCount(count: number): string {
    return `${count} ${count === 1 ? 'replica' : 'replicas'}`;
}

/**
 * The live picture's headline: "Scaled to zero", "1 replica doesn’t fit",
 * "2 replicas on fra-1, fra-2" or the bare count.
 */
export function placementHeadline({
    replicas,
    fits,
    servers,
}: {
    replicas: number;
    fits: boolean;
    /** Where the replicas would run. */
    servers: string[];
}): string {
    if (replicas === 0) {
        return 'Scaled to zero';
    }

    if (!fits) {
        return `${replicaCount(replicas)} ${replicas === 1 ? 'doesn’t' : 'don’t'} fit`;
    }

    return servers.length > 0
        ? `${replicaCount(replicas)} on ${servers.join(', ')}`
        : replicaCount(replicas);
}

/**
 * "Where it may run" folds into one line when a single server can take
 * the service and no rule is set: fleet rules mean nothing with one
 * choice (R4 E10).
 */
export function foldPlacementRules({
    eligibleServers,
    labels,
    hasError,
}: {
    eligibleServers: number;
    labels: number;
    hasError: boolean;
}): boolean {
    return eligibleServers === 1 && labels === 0 && !hasError;
}
