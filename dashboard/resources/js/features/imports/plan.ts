type Question = App.Data.Imports.NeedsYouQuestion;

/**
 * Whether a question still needs the reader: unanswered and without a safe
 * default (name_taken and domain_taken settle by their default, a reachable
 * persistent Redis by Copy).
 */
export function isOpen(question: Question): boolean {
    if (question.answer !== null || question.default !== null) {
        return false;
    }

    return (
        question.type !== 'name_taken' &&
        question.type !== 'domain_taken' &&
        question.type !== 'redis_data'
    );
}

/** The source project names behind a launchroom project, by ref. */
export function sourceProjectNames(
    projects: App.Data.Imports.Pages.ImportSourceProjectData[],
    refs: string[],
): string[] {
    return refs.map(
        (ref) => projects.find((project) => project.ref === ref)?.name ?? ref,
    );
}

/** The servers' public addresses (IPv4 first), for an allow list at the source. */
export function serverIps(
    servers: App.Data.Imports.ImportServerData[],
): string[] {
    return [
        ...new Set(
            servers
                .map((server) => server.publicIp)
                .filter((ip): ip is string => ip !== null),
        ),
    ];
}
