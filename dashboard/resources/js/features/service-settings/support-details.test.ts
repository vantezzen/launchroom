import { expect, test } from 'vitest';
import { supportSummary } from './advanced-section';

test('says what Details for support holds', () => {
    expect(supportSummary(2, 0)).toBe(
        '4 ids, the running image and 2 containers',
    );
    expect(supportSummary(1, 1)).toBe(
        '4 ids, the running image, 1 volume and 1 container',
    );
    expect(supportSummary(0, 0)).toBe('4 ids and the running image');
});
