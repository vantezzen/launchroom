import { expect, test } from 'vite-plus/test';
import { newsLine } from './channel-row';

test('a channel says which deploy news it hears', () => {
    expect(newsLine([])).toBeNull();
    expect(newsLine(['live'])).toBe('Also tells you about deploys going live');
    expect(newsLine(['preview_ready', 'live'])).toBe(
        'Also tells you about deploys going live and previews ready',
    );
    expect(newsLine(['live', 'rolled_back', 'preview_ready'])).toBe(
        'Also tells you about deploys going live, rollbacks and previews ready',
    );
});
