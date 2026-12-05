import { expect, test } from 'vitest';
import {
    headerDescription,
    heldBackSentence,
    kindCounts,
    promoteBlockedReason,
    selectionSummary,
} from './promote-words';

type Item = App.Data.Promotions.PromotionItem;

function item(overrides: Partial<Item>): Item {
    return {
        path: 'services.a.healthcheck',
        type: 'field',
        kind: 'changed',
        promotion: 'structural',
        effect: 'restart',
        label: 'Health check',
        serviceId: 'a',
        key: null,
        before: null,
        after: null,
        base: null,
        conflict: false,
        selectable: true,
        selected: true,
        secret: false,
        needsValue: false,
        acceptsValue: false,
        canCopyValue: false,
        copyBlockedReason: null,
        warning: null,
        note: null,
        dependsOn: [],
        ...overrides,
    };
}

test('counters carry their word', () => {
    expect(
        kindCounts([
            item({ kind: 'added' }),
            item({ kind: 'added' }),
            item({ kind: 'changed' }),
        ]).map((entry) => entry.text),
    ).toEqual(['2 added', '1 changed', '0 removed']);
});

test('the summary names what moves, or that nothing is selected', () => {
    expect(selectionSummary(2, 1, 'production')).toBe(
        '2 changes and 1 image to production',
    );
    expect(selectionSummary(1, 0, 'production')).toBe('1 change to production');
    expect(selectionSummary(0, 0, 'production')).toBe(
        'Nothing selected to promote to production',
    );
});

test('header and summary agree when the only difference is environment-specific', () => {
    const triggers = item({
        label: 'Deploy triggers',
        promotion: 'environment_specific',
        selected: false,
    });

    expect(headerDescription([triggers], 0, 'staging', 'production')).toBe(
        '1 difference between staging and production, nothing checked to promote',
    );
    expect(heldBackSentence([triggers], 'production')).toBe(
        '1 difference is environment-specific (deploy triggers) and stays as production has it unless you check it.',
    );
    expect(headerDescription([], 0, 'staging', 'production')).toBe(
        'production already matches staging',
    );
});

test('held-back sentence lists at most three names', () => {
    const held = ['Domains', 'Replicas', 'Memory', 'Deploy triggers'].map(
        (label) =>
            item({ label, promotion: 'environment_specific', selected: false }),
    );

    expect(heldBackSentence(held, 'production')).toBe(
        '4 differences are environment-specific (domains, replicas, memory and 1 more) and stay as production has them unless you check them.',
    );
    expect(heldBackSentence([item({})], 'production')).toBeNull();
});

test('a blocked promote says why', () => {
    expect(
        promoteBlockedReason({
            changes: 0,
            images: 0,
            missing: [],
            from: 'staging',
        }),
    ).toBe('Check a change or an image to promote it.');
    expect(
        promoteBlockedReason({
            changes: 1,
            images: 0,
            missing: ['STRIPE_KEY'],
            from: 'staging',
        }),
    ).toBe('Fill in STRIPE_KEY first, or copy the value from staging.');
    expect(
        promoteBlockedReason({
            changes: 1,
            images: 0,
            missing: [],
            from: 'staging',
        }),
    ).toBeNull();
});
