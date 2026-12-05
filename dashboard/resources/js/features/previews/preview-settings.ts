/**
 * Pure parts of project settings → Previews (U31): the provider words, the
 * "Hibernate after" choice that folds the on/off switch into one select,
 * and the one-line summary of what Advanced holds.
 */

const PROVIDERS: Record<App.Enums.Git.GitProviderKind, string> = {
    github: 'GitHub',
    gitlab: 'GitLab',
    gitea: 'Gitea',
    git: 'Git',
};

export function providerName(
    provider: App.Enums.Git.GitProviderKind | null | undefined,
): string | null {
    return provider ? PROVIDERS[provider] : null;
}

/** The "Hibernate after" select's value: minutes, or `never` for off. */
export const NEVER = 'never';

export function hibernateValue(enabled: boolean, minutes: number): string {
    return enabled ? String(minutes) : NEVER;
}

export function fromHibernateValue(
    value: string,
    fallbackMinutes: number,
): { hibernation: boolean; hibernationIdleMinutes: number } {
    return value === NEVER
        ? { hibernation: false, hibernationIdleMinutes: fallbackMinutes }
        : { hibernation: true, hibernationIdleMinutes: Number(value) };
}

type AdvancedValues = {
    baseEnvironmentId: string | null;
    maxConcurrent: number;
    expiryDays: number;
    forkPolicy: App.Enums.Previews.ForkPolicy;
    allowProductionClone: boolean;
};

/**
 * What Advanced holds, in the reader's words, from the current values:
 * "Copied from staging, 3 at once, removed after 7 days without commits,
 * no previews for forks".
 */
export function advancedSummary(
    values: AdvancedValues,
    settings: Pick<
        App.Data.Previews.PreviewSettingsData,
        'baseOptions' | 'effectiveBaseId' | 'services'
    >,
): string {
    const base = settings.baseOptions.find(
        (option) =>
            option.id ===
            (values.baseEnvironmentId ?? settings.effectiveBaseId),
    );
    const copies = settings.services.filter(
        (service) => service.strategy !== 'new_empty',
    ).length;
    const parts = [
        base ? `Copied from ${base.name}` : null,
        `${values.maxConcurrent} at once`,
        values.expiryDays > 0
            ? `removed after ${values.expiryDays} ${values.expiryDays === 1 ? 'day' : 'days'} without commits`
            : 'kept until the pull request closes',
        values.forkPolicy === 'off'
            ? 'no previews for forks'
            : 'forks after your approval',
        settings.services.length === 0
            ? null
            : copies === 0
              ? 'databases start empty'
              : `${copies} ${copies === 1 ? 'database' : 'databases'} copied or shared`,
        values.allowProductionClone ? 'production data allowed' : null,
    ].filter((part): part is string => part !== null);
    const sentence = parts.join(', ');

    return sentence.charAt(0).toUpperCase() + sentence.slice(1);
}
