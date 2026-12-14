import { describe, expect, it } from 'vitest';
import { processAdds } from './node-context-menu';

describe('processAdds', () => {
    it('offers a worker and a cron on an app, only a cron on an image', () => {
        expect(processAdds({ kind: 'app', removed: false })).toEqual([
            'add-worker',
            'add-cron',
        ]);
        expect(processAdds({ kind: 'image', removed: false })).toEqual([
            'add-cron',
        ]);
    });

    it('offers nothing on other kinds or removed nodes', () => {
        expect(processAdds({ kind: 'database', removed: false })).toEqual([]);
        expect(processAdds({ kind: 'cron', removed: false })).toEqual([]);
        expect(processAdds({ kind: 'image', removed: true })).toEqual([]);
    });
});
