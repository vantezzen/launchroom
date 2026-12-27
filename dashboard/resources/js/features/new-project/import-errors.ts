/** What an import error is about, by the lists the request was sent with. */
export type SentImport = {
    apps: {
        name: string;
        variables: { key: string }[];
        processes: { name: string }[];
    }[];
    databases: { name: string }[];
};

/**
 * Names the app (when there are several) and the variable, secret or process
 * of an error such as `apps.1.variables.0.value`: "api, STRIPE_KEY".
 */
export function importErrorSubject(
    sent: SentImport | null,
    path: string,
): string | null {
    const [list, index, field, item] = path.split('.');

    if (list === 'databases') {
        return sent?.databases[Number(index)]?.name ?? null;
    }

    const app = list === 'apps' ? sent?.apps[Number(index)] : undefined;

    if (!sent || !app) {
        return null;
    }

    const part =
        item === undefined
            ? undefined
            : field === 'variables'
              ? app.variables[Number(item)]?.key
              : field === 'processes'
                ? app.processes[Number(item)]?.name
                : field === 'secrets'
                  ? item
                  : undefined;

    return (
        [sent.apps.length > 1 ? app.name : undefined, part]
            .filter(Boolean)
            .join(', ') || null
    );
}
