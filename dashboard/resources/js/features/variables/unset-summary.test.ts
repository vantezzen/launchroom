import { describe, expect, it } from 'vitest';
import {
    CHIP_LIMIT,
    commonDrafts,
    unsetGroups,
    unsetHeadline,
    visibleKeys,
} from './unset-summary';

const unset = (
    patch: Partial<App.Data.Canvas.UnsetVariablesData> = {},
): App.Data.Canvas.UnsetVariablesData => ({
    total: 0,
    defaults: 0,
    defaultsKnown: true,
    common: [],
    withoutDefault: [],
    withDefault: [],
    ...patch,
});

describe('unsetHeadline', () => {
    it('says everything is set', () => {
        expect(unsetHeadline(unset(), 0)).toEqual({
            title: 'Every setting your code reads is set.',
            detail: null,
        });
    });

    it('leads with required secrets', () => {
        expect(unsetHeadline(unset(), 1)).toEqual({
            title: 'Your app needs 1 setting before it can start.',
            detail: null,
        });
        expect(unsetHeadline(unset({ total: 2 }), 1)).toEqual({
            title: 'Your app needs 1 setting before it can start.',
            detail: "Your code also reads 2 other settings that aren't set.",
        });
    });

    it('calms a stock Laravel app down', () => {
        expect(unsetHeadline(unset({ total: 92, defaults: 70 }), 0)).toEqual({
            title: "Your code reads 92 settings that aren't set.",
            detail: "Most have a default in your code. 22 don't.",
        });
    });

    it('covers all, none, some and a single setting', () => {
        expect(unsetHeadline(unset({ total: 3, defaults: 3 }), 0).detail).toBe(
            'All of them have a default in your code.',
        );
        expect(unsetHeadline(unset({ total: 3 }), 0).detail).toBe(
            'None of them has a default in your code.',
        );
        expect(unsetHeadline(unset({ total: 5, defaults: 2 }), 0).detail).toBe(
            '2 of them have a default in your code.',
        );
        expect(unsetHeadline(unset({ total: 1 }), 0)).toEqual({
            title: "Your code reads 1 setting that isn't set.",
            detail: "It doesn't have a default in your code.",
        });
    });

    it('asks for a new detection when the server reports no defaults', () => {
        expect(
            unsetHeadline(unset({ total: 4, defaultsKnown: false }), 0).detail,
        ).toBe(
            'Detect again to see which of them have a default in your code.',
        );
    });
});

describe('groups and drafts', () => {
    it('counts each group', () => {
        expect(
            unsetGroups(
                unset({
                    common: [
                        { key: 'MAIL_HOST', value: null, hasDefault: true },
                    ],
                    withoutDefault: ['A'],
                    withDefault: ['B', 'C'],
                }),
                2,
            ),
        ).toEqual({ required: 2, common: 1, optional: 3 });
    });

    it('starts the common form with the suggestions', () => {
        expect(
            commonDrafts([
                { key: 'MAIL_PORT', value: '587', hasDefault: true },
                { key: 'MAIL_HOST', value: null, hasDefault: true },
            ]),
        ).toEqual({ MAIL_PORT: '587', MAIL_HOST: '' });
    });
});

describe('visibleKeys', () => {
    const keys = Array.from({ length: 30 }, (_, i) => `KEY_${i}`);

    it('shows a short group whole', () => {
        expect(visibleKeys(keys.slice(0, 5), {})).toEqual({
            keys: keys.slice(0, 5),
            hidden: 0,
        });
    });

    it('caps a long group until it is expanded', () => {
        expect(visibleKeys(keys, {})).toEqual({
            keys: keys.slice(0, CHIP_LIMIT),
            hidden: 30 - CHIP_LIMIT,
        });
        expect(visibleKeys(keys, { expanded: true }).keys).toHaveLength(30);
    });

    it('shows every match while searching', () => {
        expect(visibleKeys(keys, { query: ' key_2' }).keys).toEqual([
            'KEY_2',
            ...keys.slice(20, 30),
        ]);
        expect(visibleKeys(keys, { query: 'mail' })).toEqual({
            keys: [],
            hidden: 0,
        });
    });
});
