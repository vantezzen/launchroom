import {
    parseImageReference,
    shortImageName,
    startKind,
} from './image-reference';
import { parseRepositoryUrl } from './repository-url';

type Repository = App.Data.Git.GitRepositoryData;
type Template = App.Data.Templates.TemplateSummaryData;

export type StartResult =
    | { kind: 'repository'; id: string; repository: Repository }
    | { kind: 'template'; id: string; template: Template }
    | { kind: 'address'; id: string; address: string; path: string }
    | { kind: 'image'; id: string; image: string; name: string };

export type StartGroup = {
    id: 'repositories' | 'templates' | 'address';
    label: string;
    results: StartResult[];
};

/** Exact name, start of the name, start of a word, inside the name, only in the description. */
function score(name: string, query: string, description = ''): number | null {
    const at = name.toLowerCase();

    if (at === query) {
        return 0;
    }

    if (at.startsWith(query)) {
        return 1;
    }

    if (at.split(/[^a-z0-9]+/).some((word) => word.startsWith(query))) {
        return 2;
    }

    if (at.includes(query)) {
        return 3;
    }

    return description.toLowerCase().includes(query) ? 4 : null;
}

function ranked<T>(
    items: T[],
    scoreOf: (item: T) => number | null,
    limit: number,
): { best: number; items: T[] } {
    const scored = items
        .map((item) => ({ item, score: scoreOf(item) }))
        .filter((entry) => entry.score !== null)
        .sort((a, b) => (a.score ?? 0) - (b.score ?? 0))
        .slice(0, limit);

    return {
        best: scored[0]?.score ?? Infinity,
        items: scored.map((entry) => entry.item),
    };
}

/** `github.com/owner/app` of a repository added by URL is `owner/app` to people. */
export function repositoryName(repository: Repository): string {
    return repository.provider === 'git'
        ? repository.fullName.split('/').slice(1).join('/') ||
              repository.fullName
        : repository.fullName;
}

/**
 * What the New project field offers for typed words: the team's
 * repositories and the templates, best match first, then the word read as
 * an address (`acme/shop` on GitHub) or image (`nginx`). A repository and a
 * template that match equally well keep the repository on top.
 */
export function startResults(
    input: string,
    repositories: Repository[],
    templates: Template[],
): StartGroup[] {
    const query = input.trim().toLowerCase();

    if (query === '') {
        return [];
    }

    const repos = ranked(
        repositories.filter((repository) => !repository.archived),
        (repository) => {
            const name = repositoryName(repository);

            return query.includes('/')
                ? score(name, query)
                : (score(name.split('/').pop() ?? '', query) ??
                      (score(name, query) === null ? null : 4));
        },
        6,
    );
    const found = ranked(
        templates,
        (template) =>
            score(template.name, query, `${template.tagline} ${template.id}`),
        4,
    );
    const groups: StartGroup[] = [
        {
            id: 'repositories',
            label: 'Repositories',
            results: repos.items.map((repository) => ({
                kind: 'repository',
                id: `repository-${repository.id}`,
                repository,
            })),
        },
        {
            id: 'templates',
            label: 'Templates',
            results: found.items.map((template) => ({
                kind: 'template',
                id: `template-${template.id}`,
                template,
            })),
        },
    ];

    if (found.best < repos.best) {
        groups.reverse();
    }

    const address = byAddress(input.trim());

    return [
        ...groups,
        ...(address.length > 0
            ? [
                  {
                      id: 'address' as const,
                      label: 'Elsewhere',
                      results: address,
                  },
              ]
            : []),
    ].filter((group) => group.results.length > 0);
}

/**
 * Whether the field holds one address (a git URL, an image with its tag or
 * registry) instead of words to search for.
 */
export function isAddress(input: string): boolean {
    const value = input.trim();

    if (/^(https?:\/\/|ssh:\/\/|git@|git:\/\/)/i.test(value)) {
        return true;
    }

    if (/\s/.test(value)) {
        return false;
    }

    if (startKind(value) === 'repository') {
        return /^[^/]+\.[^/]+\//.test(value);
    }

    const image = parseImageReference(value);

    return (
        image !== null &&
        (image.tag !== null ||
            image.digest !== null ||
            image.registry !== 'docker.io' ||
            value.split('/').length > 2)
    );
}

function byAddress(input: string): StartResult[] {
    const results: StartResult[] = [];
    const github = /^[A-Za-z0-9][A-Za-z0-9-]*\/[A-Za-z0-9._-]+$/.test(input)
        ? parseRepositoryUrl(`github.com/${input}`)
        : null;

    if (github?.ok) {
        results.push({
            kind: 'address',
            id: 'address-github',
            address: `https://${github.fullName}`,
            path: github.fullName,
        });
    }

    // `github.com` on the way to an address is no image name.
    const image =
        input.includes('.') && !input.includes('/')
            ? null
            : parseImageReference(input);

    if (image) {
        results.push({
            kind: 'image',
            id: 'address-image',
            image: input,
            name: shortImageName(image),
        });
    }

    return results;
}
