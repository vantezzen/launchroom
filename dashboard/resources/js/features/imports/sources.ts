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
 * What the screens add per platform beyond the server's option copy: the
 * docs anchor and the phases its reader goes through.
 */
const EXTRAS: Partial<Record<SourceKind, { docs: string; phases: Phase[] }>> = {
    dokploy: {
        docs: 'migrate/from-another-platform#dokploy',
        phases: ALL_PHASES,
    },
    coolify: {
        docs: 'migrate/from-another-platform#coolify',
        phases: ALL_PHASES,
    },
    railway: {
        docs: 'migrate/from-another-platform#railway',
        phases: ALL_PHASES.filter((phase) => phase !== 'backups'),
    },
};

export function sourceDocs(kind: SourceKind): string {
    return EXTRAS[kind]?.docs ?? 'migrate/from-another-platform';
}

export function sourcePhases(kind: SourceKind): Phase[] {
    return EXTRAS[kind]?.phases ?? ALL_PHASES;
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
