import { describe, expect, it } from 'vitest';
import { distinctNames } from './service-list';

const service = (name: string, detail: string) => ({ name, detail });

describe('distinctNames', () => {
    it('adds the project, or the environment too, only where a name repeats', () => {
        expect(
            distinctNames([
                service('postgres', 'Shop / production'),
                service('postgres', 'Blog / production'),
                service('redis', 'Shop / production'),
            ]),
        ).toEqual(['postgres (Shop)', 'postgres (Blog)', 'redis']);
        expect(
            distinctNames([
                service('postgres', 'Shop / production'),
                service('postgres', 'Shop / staging'),
            ]),
        ).toEqual([
            'postgres (Shop / production)',
            'postgres (Shop / staging)',
        ]);
    });
});
