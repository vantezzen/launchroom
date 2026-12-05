type Unset = App.Data.Canvas.UnsetVariablesData;

const settings = (count: number) => (count === 1 ? 'setting' : 'settings');

/**
 * The one sentence over Build's settings card (U20): how many settings the
 * code reads that aren't set, then what that means. "Your code reads 92
 * settings that aren't set." and "Most have a default in your code."
 */
export function unsetHeadline(
    unset: Unset,
    required: number,
): { title: string; detail: string | null } {
    if (required > 0) {
        return {
            title: `Your app needs ${required} ${settings(required)} before it can start.`,
            detail:
                unset.total === 0
                    ? null
                    : `Your code also reads ${unset.total} other ${settings(unset.total)} that ${unset.total === 1 ? "isn't" : "aren't"} set.`,
        };
    }

    if (unset.total === 0) {
        return { title: 'Every setting your code reads is set.', detail: null };
    }

    const title = `Your code reads ${unset.total} ${settings(unset.total)} that ${unset.total === 1 ? "isn't" : "aren't"} set.`;

    if (!unset.defaultsKnown) {
        return {
            title,
            detail: 'Detect again to see which of them have a default in your code.',
        };
    }

    const without = unset.total - unset.defaults;
    const detail =
        unset.defaults === unset.total
            ? unset.total === 1
                ? 'It has a default in your code.'
                : 'All of them have a default in your code.'
            : unset.defaults * 2 > unset.total
              ? `Most have a default in your code. ${without} ${without === 1 ? "doesn't" : "don't"}.`
              : unset.defaults === 0
                ? unset.total === 1
                    ? "It doesn't have a default in your code."
                    : 'None of them has a default in your code.'
                : `${unset.defaults} of them have a default in your code.`;

    return { title, detail };
}

/** How many settings sit in each group, for the group chips. */
export function unsetGroups(unset: Unset, required: number) {
    return {
        required,
        common: unset.common.length,
        optional: unset.withoutDefault.length + unset.withDefault.length,
    };
}

/**
 * Values the common-settings form starts with: the suggestion where there
 * is one, else empty.
 */
export function commonDrafts(
    common: App.Data.Canvas.CommonVariableData[],
): Record<string, string> {
    return Object.fromEntries(
        common.map((item) => [item.key, item.value ?? '']),
    );
}

/** Chips a group shows before "Show all N". */
export const CHIP_LIMIT = 12;

/** A group with more keys than this gets a search field. */
export const SEARCH_FROM = 20;

/**
 * The keys a chip group shows: every match while searching (case-
 * insensitive, anywhere in the name), all of them once expanded, else the
 * first CHIP_LIMIT. `hidden` is what "Show all N" would add.
 */
export function visibleKeys(
    keys: string[],
    { query = '', expanded = false }: { query?: string; expanded?: boolean },
): { keys: string[]; hidden: number } {
    const needle = query.trim().toLowerCase();

    if (needle !== '') {
        return {
            keys: keys.filter((key) => key.toLowerCase().includes(needle)),
            hidden: 0,
        };
    }

    if (expanded || keys.length <= CHIP_LIMIT) {
        return { keys, hidden: 0 };
    }

    return {
        keys: keys.slice(0, CHIP_LIMIT),
        hidden: keys.length - CHIP_LIMIT,
    };
}
