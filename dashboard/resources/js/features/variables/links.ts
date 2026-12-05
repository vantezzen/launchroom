import services from '@/routes/projects/services';

export type ServiceRoute = [
    project: string,
    environment: string,
    service: string,
];

/**
 * The service's Variables, optionally opening the add dialog for one key
 * (`add`, `type=secret`) or the import dialog with prefilled lines
 * (`import`). One place, so every link follows where Variables lives.
 */
export function variablesHref(
    route: ServiceRoute,
    query: { add?: string; type?: 'secret'; import?: string } = {},
): string {
    // The panel's Variables tab (D121).
    const base = services.show({
        project: route[0],
        environment: route[1],
        service: route[2],
        tab: 'variables',
    }).url;
    const params = new URLSearchParams(
        Object.entries(query).filter(
            (entry): entry is [string, string] => entry[1] !== undefined,
        ),
    ).toString();

    return params === '' ? base : `${base}?${params}`;
}

/** The react-query key of a service's variables (the Variables page and the forms that stage variables). */
export function serviceVariablesKey(environment: string, service: string) {
    return ['service-variables', environment, service] as const;
}
