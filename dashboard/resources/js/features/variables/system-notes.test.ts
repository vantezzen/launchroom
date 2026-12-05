import { describe, expect, it } from 'vitest';
import { referenceSources, systemNote } from './system-notes';

describe('system notes', () => {
    it('prefers the server note and knows the built-in keys', () => {
        expect(systemNote('APP_URL', 'Set from PUBLIC_URL for Laravel')).toBe(
            'Set from PUBLIC_URL for Laravel',
        );
        expect(systemNote('PORT', null)).toBe('The port your app listens on.');
        expect(systemNote('SOMETHING', null)).toBeNull();
    });
});

describe('referenceSources', () => {
    it('names each service once', () => {
        expect(
            referenceSources([
                'postgres.DATABASE_URL',
                'postgres.PGHOST',
                'shared.API_BASE',
                'OTHER',
            ]),
        ).toEqual(['postgres', 'shared variables']);
    });
});
