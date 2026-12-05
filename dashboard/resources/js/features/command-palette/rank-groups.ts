import { Children, cloneElement, Fragment, isValidElement } from 'react';
import type { ReactElement, ReactNode } from 'react';
import { paletteFilter } from './ranking';

/** The best rows of a group while typing; the rest are a more specific query away. */
const ROWS_PER_GROUP = 8;

type GroupProps = { heading?: ReactNode; children?: ReactNode };
type ItemProps = { value?: string; keywords?: string[] };

function flatten(nodes: ReactNode): ReactElement[] {
    return Children.toArray(nodes).flatMap((node) => {
        if (!isValidElement(node)) {
            return [];
        }

        if (node.type === Fragment) {
            return flatten((node.props as { children?: ReactNode }).children);
        }

        return [node];
    });
}

/**
 * ⌘K while typing (U05): scores every row with `paletteFilter`, drops the
 * ones that don't match, sorts the rows inside each group and the groups by
 * their best row. The palette does this itself (cmdk's `shouldFilter` is
 * off) so the order is the one the ranking tests check, and keyboard
 * navigation follows what is on screen.
 */
export function rankGroups(
    groups: ReactNode,
    search: string,
): { groups: ReactElement[]; count: number } {
    let count = 0;
    const ranked = flatten(groups)
        .map((group, index) => {
            const props = group.props as GroupProps;
            const rows = flatten(props.children)
                .map((row) => {
                    const { value, keywords } = row.props as ItemProps;

                    return {
                        row,
                        score:
                            value === undefined
                                ? 0
                                : paletteFilter(value, search, keywords),
                    };
                })
                .filter((entry) => entry.score > 0)
                .sort((a, b) => b.score - a.score)
                // One group never pushes the others out of sight.
                .slice(0, ROWS_PER_GROUP);
            count += rows.length;

            return {
                index,
                score: rows[0]?.score ?? 0,
                group: cloneElement(
                    group as ReactElement<GroupProps>,
                    // Nested fragments repeat React's keys (".0"): number them anew.
                    { key: `group-${index}` },
                    rows.map((entry) => entry.row),
                ),
            };
        })
        .filter((entry) => entry.score > 0)
        .sort((a, b) => b.score - a.score || a.index - b.index);

    return { groups: ranked.map((entry) => entry.group), count };
}
