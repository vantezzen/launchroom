/**
 * One line per variable launchroom sets on every deploy (U32), for the
 * folded "added by launchroom" list. Framework aliases and HOST carry their
 * own note from the server.
 */
const NOTES: Record<string, string> = {
    LAUNCHROOM: 'Tells your code it runs on launchroom.',
    LAUNCHROOM_PROJECT_ID: 'The id of this project.',
    LAUNCHROOM_ENVIRONMENT: 'The name of this environment.',
    LAUNCHROOM_ENVIRONMENT_ID: 'The id of this environment.',
    LAUNCHROOM_ENVIRONMENT_KIND:
        'Whether this is production, another environment or a preview.',
    LAUNCHROOM_SERVICE: 'The internal name of this service.',
    LAUNCHROOM_SERVICE_ID: 'The id of this service.',
    PRIVATE_HOST: 'The name other services reach this one at.',
    PRIVATE_URL: 'The address other services use to reach this one.',
    PORT: 'The port your app listens on.',
    DOMAIN: 'The first domain of this service.',
    DOMAINS: 'Every domain of this service.',
    PUBLIC_URL: 'The address visitors open.',
    PUBLIC_URLS: 'Every address visitors can open.',
};

export function systemNote(key: string, note: string | null): string | null {
    return note ?? NOTES[key] ?? null;
}

/**
 * The services a variable's references read from, as words beside its key
 * ("from postgres"): `postgres.DATABASE_URL` → postgres, `shared.KEY` →
 * shared variables. Same-scope references (`KEY`) name nothing.
 */
export function referenceSources(references: string[]): string[] {
    const sources = references
        .filter((reference) => reference.includes('.'))
        .map((reference) => reference.split('.', 1)[0])
        .map((scope) => (scope === 'shared' ? 'shared variables' : scope));

    return [...new Set(sources)];
}
