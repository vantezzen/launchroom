import { describe, expect, test } from 'vite-plus/test';
import { unshownErrors } from './form-errors';

describe('unshownErrors', () => {
    test('leaves out what a field shows', () => {
        const errors = {
            name: 'The name is taken.',
            'apps.0.name': 'The name is taken.',
            'inputs.domain': 'Enter a domain.',
        };

        expect(
            unshownErrors(errors, ['name', 'apps.0.name', 'inputs.*']),
        ).toEqual([]);
    });

    test('a shown field doesn’t cover the ones below or beside it', () => {
        const errors = { 'apps.1.name': 'One.', 'name.first': 'Two.' };

        expect(
            unshownErrors(errors, ['apps.0.name', 'name']).map(
                (error) => error.message,
            ),
        ).toEqual(['One.', 'Two.']);
    });

    test('says what an error is about and drops list positions', () => {
        expect(
            unshownErrors(
                {
                    'apps.0.externals':
                        'The apps.0.externals field is required.',
                    'apps.1.variables.3.value':
                        'The apps.1.variables.3.value field is too long.',
                },
                [],
                (path) => (path.startsWith('apps.0') ? 'web' : 'api'),
            ),
        ).toEqual([
            { subject: 'web', message: 'The externals field is required.' },
            { subject: 'api', message: 'The value field is too long.' },
        ]);
    });

    test('keeps versions and addresses in messages', () => {
        const message = 'Use 10.0.0.1 or app.example.com, not v1.2.3.';

        expect(unshownErrors({ 'apps.0.host': message }, [])[0].message).toBe(
            message,
        );
    });

    test('says the same thing once', () => {
        expect(
            unshownErrors({ a: 'Try again.', b: 'Try again.' }, []),
        ).toHaveLength(1);
    });
});
