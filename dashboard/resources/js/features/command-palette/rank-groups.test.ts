import { createElement, Fragment } from 'react';
import type { ReactElement, ReactNode } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { rankGroups } from './rank-groups';
import { paletteValue } from './ranking';

const Group = (props: { heading: string; children?: ReactNode }) =>
    props.children;
const Item = (props: { value: string; keywords?: string[] }) => props.value;
const group = (heading: string, ...items: ReactElement[]) =>
    createElement(Group, { heading, key: heading }, ...items);
const item = (
    tier: 'page' | 'context' | 'object' | 'command',
    label: string,
    keywords: string[] = [],
) =>
    createElement(Item, {
        key: label,
        value: paletteValue(tier, label, label),
        keywords,
    });

describe('rankGroups (U05)', () => {
    const tree = [
        group(
            'Commands',
            item('context', 'Logs of web'),
            item('context', 'Domains of web', ['custom', 'dns']),
        ),
        // Groups inside a fragment, as the palette renders its objects.
        createElement(
            Fragment,
            { key: 'data' },
            group('Servers', item('object', 'control plane', ['server'])),
            group('Settings', item('page', 'Dashboard domain', ['settings'])),
        ),
    ];
    const headings = (search: string) =>
        rankGroups(tree, search).groups.map(
            (entry) => (entry.props as { heading: string }).heading,
        );

    it('keeps only groups with a match, best first', () => {
        expect(headings('custom domain')[0]).toBe('Commands');
        expect(headings('custom domain')).not.toContain('Servers');
        expect(headings('domain')).toEqual(['Commands', 'Settings']);
    });

    it('counts nothing when nothing matches', () => {
        expect(rankGroups(tree, 'qqxz').count).toBe(0);
    });

    it('gives every group its own key across fragments', () => {
        const keys = rankGroups(tree, 'o').groups.map((entry) => entry.key);

        expect(new Set(keys).size).toBe(keys.length);
    });
});
