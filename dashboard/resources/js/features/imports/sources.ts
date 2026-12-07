import { labelOf, vocabulary } from '@/lib/vocabulary';

export type SourceKind = App.Enums.Imports.ImportSourceKind;
export type SourceOption = App.Data.Imports.Pages.ImportSourceOptionData;

type Phase = App.Enums.Imports.DiscoveryPhase;

const ALL_PHASES: Phase[] = [
    'projects',
    'services',
    'variables',
    'databases',
    'domains',
    'backups',
];

/**
 * The phases each reader goes through (hosted platforms keep no backups
 * launchroom reads; Vercel finds its databases through variables).
 */
const PHASES: Partial<Record<SourceKind, Phase[]>> = {
    railway: ALL_PHASES.filter((phase) => phase !== 'backups'),
    heroku: ALL_PHASES.filter((phase) => phase !== 'backups'),
    netlify: ALL_PHASES.filter((phase) => phase !== 'backups'),
    render: ALL_PHASES.filter((phase) => phase !== 'backups'),
    vercel: ['projects', 'services', 'variables', 'domains'],
    fly: ['projects', 'services', 'variables', 'databases', 'domains'],
    // Two reads for the whole instance (CapRover), or a list and inspects (Portainer).
    caprover: ['projects', 'services', 'databases'],
    portainer: ['projects', 'services', 'databases'],
    // The server reads everything in one task (D143), then the containers are mapped.
    docker_host: ['projects', 'services'],
};

/** The user guide's section for a platform (the server's option says it). */
export function sourceDocs(option: Pick<SourceOption, 'docs'>): string {
    return option.docs;
}

export function sourcePhases(kind: SourceKind): Phase[] {
    return PHASES[kind] ?? ALL_PHASES;
}

/**
 * A token label inside a sentence: "the API key", "the account or team
 * token". Acronyms keep their case.
 */
export function tokenNoun(option: Pick<SourceOption, 'tokenLabel'>): string {
    const label = option.tokenLabel;

    return /^[A-Z]{2}/.test(label)
        ? label
        : label.charAt(0).toLowerCase() + label.slice(1);
}

/** "Railway", "Fly.io", "A Docker host". */
export function sourceLabel(kind: SourceKind): string {
    return labelOf(vocabulary.Imports.ImportSourceKind, kind) ?? kind;
}

/** "Settings → Profile → API keys" as parts, the platform first. */
export function tokenPath(option: SourceOption): string[] {
    return [
        option.label,
        ...option.tokenWhere
            .split(/\s*(?:→|>|›)\s*/)
            .map((part) => part.trim())
            .filter(Boolean),
    ];
}
