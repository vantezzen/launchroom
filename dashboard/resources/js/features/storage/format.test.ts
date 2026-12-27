import { expect, test } from 'vite-plus/test';
import { aboutRange } from './format';

test('a range names a shared unit once', () => {
    expect(aboutRange(60, 360)).toBe('about 1 to 6 min');
    expect(aboutRange(3600, 3 * 3600)).toBe('about 1 to 3 hours');
    expect(aboutRange(45 * 60, 5400)).toBe('about 45 min to 1.5 hours');
    expect(aboutRange(20, 360)).toBe('less than a minute to 6 min');
    expect(aboutRange(300, 310)).toBe('about 5 min');
});
