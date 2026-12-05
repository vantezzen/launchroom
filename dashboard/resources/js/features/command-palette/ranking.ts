/**
 * ⌘K ranking (U05, D119). cmdk scores every row's `value` with a fuzzy
 * matcher, which found "backup" in the letters of a service's ULID. Rows
 * here carry a structured value instead (`paletteValue`): what kind of row
 * it is, the words people search for, and an id that keeps the value
 * unique but is never scored. `paletteFilter` scores a row (rank-groups).
 *
 * Every search word has to match a word of the row (whole word, prefix, a
 * plural, or a synonym), so "custom domain" finds the Domains rows and
 * nothing else. For a one-word query pages and settings come first, then
 * the open project's commands, objects, and other projects' commands.
 */

/** What a row is, which decides its rank when scores tie. */
export type PaletteTier =
    /** Pages, settings pages and create verbs. */
    | 'page'
    /** Commands of the open project's services. */
    | 'context'
    /** Projects, services, deployments, servers. */
    | 'object'
    /** Commands of other projects' services. */
    | 'command'
    /** Always shown last while typing ("Search the docs for …"). */
    | 'fallback';

const SEPARATOR = '~~';

/**
 * A row's cmdk `value`: `id` only keeps values unique (cmdk keys its
 * selection by value) and is not searched.
 */
export function paletteValue(
    tier: PaletteTier,
    words: string,
    id = '',
): string {
    return [tier, words, id].join(SEPARATOR);
}

/** Words that mean the same thing to someone looking for a place. */
const SYNONYMS: string[][] = [
    ['domain', 'dns', 'hostname', 'custom'],
    ['variable', 'env', 'var', 'secret', 'config', 'dotenv'],
    ['rollback', 'undo', 'revert', 'previous'],
    ['backup', 'restore', 'snapshot'],
    ['log', 'output', 'tail'],
    ['restart', 'reboot'],
    ['redeploy', 'rebuild', 'deploy'],
    ['member', 'people', 'invite', 'user', 'teammate'],
    ['token', 'api', 'cli'],
    ['metric', 'analytic', 'traffic', 'usage'],
];

type Scored = Exclude<PaletteTier, 'fallback'>;

const TIER_WEIGHT: Record<'one' | 'many', Record<Scored, number>> = {
    // One word ("backup", "domain"): where to go beats what to run.
    one: { page: 1, context: 0.95, object: 0.9, command: 0.7 },
    many: { page: 1, context: 1, object: 0.95, command: 0.9 },
};

/** Below every real match, above hidden. */
const FALLBACK_SCORE = 0.001;

/** "backups" and "backup", "domains" and "domain" are the same word. */
export function stem(word: string): string {
    if (word.length > 3 && word.endsWith('s') && !word.endsWith('ss')) {
        return word.slice(0, -1);
    }

    return word;
}

function wordsOf(text: string): string[] {
    return text
        .toLowerCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter(Boolean)
        .map(stem);
}

function synonymsOf(word: string): string[] {
    return SYNONYMS.filter((group) => group.includes(word))
        .flat()
        .filter((other) => other !== word);
}

/** How well one search word matches one row word, 0 to 1. */
function wordScore(search: string, word: string): number {
    if (word === search) {
        return 1;
    }

    if (word.startsWith(search)) {
        return 0.8;
    }

    if (search.length >= 3 && word.includes(search)) {
        return 0.45;
    }

    return 0;
}

function bestScore(search: string, words: string[]): number {
    let best = 0;

    for (const word of words) {
        best = Math.max(best, wordScore(search, word));
    }

    for (const synonym of synonymsOf(search)) {
        for (const word of words) {
            // A synonym counts when it is the whole word ("dns" for domain).
            if (word === synonym) {
                best = Math.max(best, 0.75);
            }
        }
    }

    return best;
}

function parse(value: string): { tier: PaletteTier; text: string } {
    const parts = value.split(SEPARATOR);

    if (parts.length < 2) {
        return { tier: 'object', text: value };
    }

    return { tier: parts[0] as PaletteTier, text: parts[1] };
}

/**
 * cmdk's `filter(value, search, keywords)`: 0 hides the row, higher ranks
 * it higher (cmdk sorts rows and groups by it).
 */
export function paletteFilter(
    value: string,
    search: string,
    keywords: string[] = [],
): number {
    const query = wordsOf(search);

    if (query.length === 0) {
        return 1;
    }

    const { tier, text } = parse(value);

    if (tier === 'fallback') {
        return FALLBACK_SCORE;
    }

    const label = wordsOf(text);
    const extra = wordsOf(keywords.join(' '));
    let total = 0;

    for (const word of query) {
        const inLabel = bestScore(word, label);
        const inKeywords = bestScore(word, extra) * 0.85;
        const score = Math.max(inLabel, inKeywords);

        if (score === 0) {
            return 0;
        }

        total += score;
    }

    let score = total / query.length;
    const joinedQuery = query.join('');
    const joinedLabel = label.join('');

    // The row is what was typed (a service called "api"), or starts with
    // it ("Backups" for "backup", "Roll back web" for "rollback").
    if (joinedLabel === joinedQuery) {
        score += 0.35;
    } else if (joinedLabel.startsWith(joinedQuery)) {
        score += 0.15;
    }

    return score * TIER_WEIGHT[query.length === 1 ? 'one' : 'many'][tier];
}
