/**
 * The words of Compare & promote (U34): counters say what their number
 * means, the summary and the header agree, and a disabled action says why.
 */

type Item = App.Data.Promotions.PromotionItem;
type Kind = App.Enums.ChangeKind;

export const KIND_WORDS: Record<Kind, { sign: string; word: string }> = {
    added: { sign: '+', word: 'added' },
    changed: { sign: '~', word: 'changed' },
    removed: { sign: '−', word: 'removed' },
};

const KINDS: Kind[] = ['added', 'changed', 'removed'];

function count(n: number, one: string, many: string): string {
    return `${n} ${n === 1 ? one : many}`;
}

/** "2 added", "1 changed", "0 removed", in that order. */
export function kindCounts(
    items: Item[],
): { kind: Kind; total: number; text: string }[] {
    return KINDS.map((kind) => {
        const total = items.filter((item) => item.kind === kind).length;

        return { kind, total, text: `${total} ${KIND_WORDS[kind].word}` };
    });
}

/**
 * What the action moves: "2 changes and 1 image to production", or
 * "Nothing selected to promote to production".
 */
export function selectionSummary(
    changes: number,
    images: number,
    to: string,
): string {
    if (changes === 0 && images === 0) {
        return `Nothing selected to promote to ${to}`;
    }

    const parts = [
        changes > 0 && count(changes, 'change', 'changes'),
        images > 0 && count(images, 'image', 'images'),
    ].filter((part): part is string => Boolean(part));

    return `${parts.join(' and ')} to ${to}`;
}

/** Differences that aren't checked by default: environment-specific or never promoted. */
export function heldBack(items: Item[]): Item[] {
    return items.filter(
        (item) =>
            !item.selected &&
            (item.promotion === 'environment_specific' ||
                item.promotion === 'never' ||
                !item.selectable),
    );
}

/**
 * One sentence for what stays per environment: "1 difference is
 * environment-specific (deploy triggers) and stays as production has it
 * unless you check it."
 */
export function heldBackSentence(items: Item[], to: string): string | null {
    const held = heldBack(items);

    if (held.length === 0) {
        return null;
    }

    const names = [...new Set(held.map((item) => item.label.toLowerCase()))];
    const shown =
        names.length > 3
            ? `${names.slice(0, 3).join(', ')} and ${names.length - 3} more`
            : names.join(', ');
    const subject =
        held.length === 1
            ? '1 difference is environment-specific'
            : `${held.length} differences are environment-specific`;

    return `${subject} (${shown}) and ${held.length === 1 ? 'stays' : 'stay'} as ${to} has ${held.length === 1 ? 'it' : 'them'} unless you check ${held.length === 1 ? 'it' : 'them'}.`;
}

/**
 * The page description: how many differences there are and how many are
 * checked to move, so it never contradicts the summary card.
 */
export function headerDescription(
    items: Item[],
    images: number,
    from: string,
    to: string,
): string {
    const differences = items.length;
    const promotable = items.filter((item) => item.selected).length;

    if (differences === 0 && images === 0) {
        return `${to} already matches ${from}`;
    }

    if (differences === 0) {
        return `${to} has ${from}’s configuration. Only the code differs.`;
    }

    if (promotable === 0) {
        return `${count(differences, 'difference', 'differences')} between ${from} and ${to}, nothing checked to promote`;
    }

    return `${count(differences, 'difference', 'differences')} between ${from} and ${to}, ${promotable} checked to promote`;
}

/** Why Promote can't run, or null when it can. */
export function promoteBlockedReason({
    changes,
    images,
    missing,
    from,
}: {
    changes: number;
    images: number;
    missing: string[];
    from: string;
}): string | null {
    if (changes === 0 && images === 0) {
        return 'Check a change or an image to promote it.';
    }

    if (missing.length > 0) {
        return `Fill in ${missing.join(', ')} first, or copy the value from ${from}.`;
    }

    return null;
}
