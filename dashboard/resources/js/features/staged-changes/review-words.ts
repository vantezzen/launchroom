import { listNames } from '@/lib/format';

type Changes = App.Data.StagedChanges.StagedChangesData;
type Gap = App.Data.StagedChanges.ShortGapData;

/**
 * The review's primary label (U33): "Deploy" before the first deploy,
 * "Apply 3 changes", or "Apply with a short gap" when a service only fits
 * once its old copy stops.
 */
export function applyLabel(changes: Changes, shortGap: boolean): string {
    if (changes.neverDeployed) {
        return 'Deploy';
    }

    if (shortGap) {
        return 'Apply with a short gap';
    }

    return `Apply ${changes.count} ${changes.count === 1 ? 'change' : 'changes'}`;
}

/**
 * Discard names what it drops (G2): "Discard web's changes" when one
 * service has them all, else "Discard all 4 changes".
 */
export function discardLabel(changes: Changes): string {
    const services = changes.groups.filter((group) => group.serviceId !== null);

    if (services.length === 1 && changes.groups.length === 1) {
        return `Discard ${services[0].slug ?? services[0].name}’s changes`;
    }

    return changes.count === 1
        ? 'Discard 1 change'
        : `Discard all ${changes.count} changes`;
}

/**
 * The short gap before Apply (U02, docs/04 §8): services that fit only
 * when the old copy stops first. `ask` are the ones applying asks for,
 * `allowed` one line for those whose settings already allow it.
 */
export function shortGapLines(gaps: Gap[]): {
    ask: string[];
    title: string;
    body: string;
    allowed: string | null;
} {
    const ask = gaps.filter((gap) => !gap.allowed);
    const allowed = gaps.filter((gap) => gap.allowed);
    const servers = [...new Set(ask.map((gap) => gap.serverName))];
    const names = listNames(ask.map((gap) => gap.name));
    const one = ask.length === 1;

    return {
        ask: ask.map((gap) => gap.serviceId),
        title: one
            ? `${names} updates with a short gap`
            : `${names} update with a short gap`,
        body: `${listNames(servers)} ${servers.length === 1 ? 'has' : 'have'} room for one copy of ${one ? 'it' : 'each'}. The update stops the old one first, so ${one ? 'it is' : 'they are'} offline for a few seconds.`,
        allowed:
            allowed.length === 0
                ? null
                : `${listNames(allowed.map((gap) => gap.name))} ${allowed.length === 1 ? 'stops' : 'stop'} for a few seconds while updating, as ${allowed.length === 1 ? 'its' : 'their'} settings allow.`,
    };
}
