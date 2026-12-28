import { stripAnsi } from '@/features/logs/ansi';
import type { LogEntry, LogLevel } from './types';

/** Keys the query bar understands (design-system §5.5). */
const QUERY_KEYS = [
    'service',
    'level',
    'deployment',
    'server',
    'stream',
    'environment',
    'project',
] as const;
export type QueryKey = (typeof QUERY_KEYS)[number];

type QueryFilter = { key: QueryKey; value: string; negated: boolean };

type LogQuery = {
    filters: QueryFilter[];
    /** Free-text terms; quoted phrases stay one term. Lowercase. */
    text: string[];
    /** Terms after a `-`: lines that contain one are left out. Lowercase. */
    excluded: string[];
};

const LEVEL_ALIASES: Record<string, LogLevel> = {
    err: 'error',
    error: 'error',
    fatal: 'error',
    warn: 'warning',
    warning: 'warning',
    info: 'info',
    debug: 'debug',
};

function tokenize(input: string): string[] {
    const tokens: string[] = [];
    const pattern = /(-?[a-z]+:"[^"]*"?|-?[a-z]+:\S+|-?"[^"]*"?|\S+)/gi;

    for (const match of input.matchAll(pattern)) {
        tokens.push(match[0]);
    }

    return tokens;
}

function unquote(value: string): string {
    return value.replace(/^"/, '').replace(/"$/, '');
}

/**
 * Parses `service:api -level:debug "connection refused" timeout` into
 * filters and text terms; `-timeout` or `-"connection refused"` excludes.
 * Quoted, a leading minus is text (`"-1"`), as is a double one (`--force`).
 * Unknown keys and empty values stay text, so the
 * parser never loses what the user typed.
 */
export function parseLogQuery(input: string): LogQuery {
    const filters: QueryFilter[] = [];
    const text: string[] = [];
    const excluded: string[] = [];

    for (const token of tokenize(input)) {
        const match = /^(-?)([a-z]+):(.+)$/i.exec(token);
        const key = match?.[2].toLowerCase();

        if (match && key && (QUERY_KEYS as readonly string[]).includes(key)) {
            let value = unquote(match[3]).trim();

            if (value !== '') {
                if (key === 'level') {
                    value =
                        LEVEL_ALIASES[value.toLowerCase()] ??
                        value.toLowerCase();
                }

                filters.push({
                    key: key as QueryKey,
                    value,
                    negated: match[1] === '-',
                });
                continue;
            }
        }

        const negated = /^-[^-]/.test(token);
        const term = unquote(negated ? token.slice(1) : token)
            .trim()
            .toLowerCase();

        if (term !== '') {
            (negated ? excluded : text).push(term);
        }
    }

    return { filters, text, excluded };
}

/** Inverse of `parseLogQuery` (normalised): used when chips or the rail change the query. */
export function serializeLogQuery(query: LogQuery): string {
    const quote = (value: string) => (/\s/.test(value) ? `"${value}"` : value);

    return [
        ...query.filters.map(
            (filter) =>
                `${filter.negated ? '-' : ''}${filter.key}:${quote(filter.value)}`,
        ),
        // A term that starts with a minus keeps its quotes, or it would exclude.
        ...query.text.map((term) =>
            term.startsWith('-') ? `"${term}"` : quote(term),
        ),
        ...query.excluded.map((term) =>
            term.startsWith('-') ? `-"${term}"` : `-${quote(term)}`,
        ),
    ].join(' ');
}

/** Adds or removes `key:value` (non-negated) in the query string. */
export function toggleFilter(
    input: string,
    key: QueryKey,
    value: string,
): string {
    const query = parseLogQuery(input);
    const exists = query.filters.some(
        (filter) =>
            filter.key === key && filter.value === value && !filter.negated,
    );

    return serializeLogQuery({
        ...query,
        filters: exists
            ? query.filters.filter(
                  (filter) =>
                      !(
                          filter.key === key &&
                          filter.value === value &&
                          !filter.negated
                      ),
              )
            : [...query.filters, { key, value, negated: false }],
    });
}

/**
 * Sets `key:value` (or `-key:value` when `negated`) in the query, replacing
 * the same value with the other polarity: "Only this" and "Hide this" in
 * the line details.
 */
export function setFilter(
    input: string,
    key: QueryKey,
    value: string,
    negated: boolean,
): string {
    const query = parseLogQuery(input);

    return serializeLogQuery({
        ...query,
        filters: [
            ...query.filters.filter(
                (filter) => !(filter.key === key && filter.value === value),
            ),
            { key, value, negated },
        ],
    });
}

/** The query with only the given keys' filters kept and no text: the context around one line. */
export function keepOnly(input: string, keys: QueryKey[]): string {
    const query = parseLogQuery(input);

    return serializeLogQuery({
        filters: query.filters.filter((filter) => keys.includes(filter.key)),
        text: [],
        excluded: [],
    });
}

/** Removes `key:value` in either polarity. */
export function removeFilter(
    input: string,
    key: QueryKey,
    value: string,
): string {
    const query = parseLogQuery(input);

    return serializeLogQuery({
        ...query,
        filters: query.filters.filter(
            (filter) => !(filter.key === key && filter.value === value),
        ),
    });
}

/** Every filter removed, the text search kept: the rail's "Reset". */
export function clearFilters(input: string): string {
    return serializeLogQuery({ ...parseLogQuery(input), filters: [] });
}

/** Whether the query holds `key:value` with this polarity. */
export function hasFilter(
    input: string,
    key: QueryKey,
    value: string,
    negated = false,
): boolean {
    return parseLogQuery(input).filters.some(
        (filter) =>
            filter.key === key &&
            filter.value === value &&
            filter.negated === negated,
    );
}

function field(entry: LogEntry, key: QueryKey): string {
    return String(entry[key] ?? '').toLowerCase();
}

/**
 * Client-side matcher (for live tails and tests; the server applies the same
 * semantics for stored logs): filters with the same key are OR'd, different
 * keys AND'd, negations exclude, every text term must appear in the message
 * and no excluded one may.
 */
export function matchesQuery(entry: LogEntry, query: LogQuery): boolean {
    const byKey = new Map<QueryKey, QueryFilter[]>();

    for (const filter of query.filters) {
        byKey.set(filter.key, [...(byKey.get(filter.key) ?? []), filter]);
    }

    for (const [key, filters] of byKey) {
        const value = field(entry, key);
        const positive = filters.filter((filter) => !filter.negated);

        if (
            filters.some(
                (filter) =>
                    filter.negated && value === filter.value.toLowerCase(),
            )
        ) {
            return false;
        }

        if (
            positive.length > 0 &&
            !positive.some((filter) => value === filter.value.toLowerCase())
        ) {
            return false;
        }
    }

    if (query.text.length > 0 || query.excluded.length > 0) {
        const message = stripAnsi(entry.message).toLowerCase();

        return (
            query.text.every((term) => message.includes(term)) &&
            !query.excluded.some((term) => message.includes(term))
        );
    }

    return true;
}
