import { listNames } from '@/lib/format';

type Group = Pick<
    App.Data.StagedChanges.StagedServiceData,
    'name' | 'slug' | 'effect'
>;

/** What interrupts a running service, in the words of EFFECTS. */
const INTERRUPTIONS: Partial<Record<App.Enums.ChangeEffect, string>> = {
    rebuild: 'will rebuild',
    restart: 'will restart',
};

/**
 * What Apply does, for the panel's bar: the open service first, then every
 * other service that rebuilds or restarts with it ("web and api will
 * restart", "web changes routing, api will restart").
 */
export function stagedConsequence(
    own: { name: string; consequence: string },
    others: Group[],
): string {
    const parts = new Map([[own.consequence, [own.name]]]);

    for (const group of others) {
        const consequence = INTERRUPTIONS[group.effect];

        if (consequence) {
            parts.set(consequence, [
                ...(parts.get(consequence) ?? []),
                group.slug ?? group.name,
            ]);
        }
    }

    return [...parts]
        .map(([consequence, names]) => `${listNames(names)} ${consequence}`)
        .join(', ');
}
