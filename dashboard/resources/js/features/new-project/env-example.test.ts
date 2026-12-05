import { readFileSync } from 'node:fs';
import { expect, test } from 'vite-plus/test';
import { fillableKeys, suggestSecret } from './env-example';

const vectors = JSON.parse(
    readFileSync(
        new URL(
            '../../../../tests/Fixtures/secret-key-vectors.json',
            import.meta.url,
        ),
        'utf8',
    ),
) as { key: string; secret: boolean }[];

test.each(vectors)(
    'suggestSecret($key) matches VariableType::suggestFor',
    ({ key, secret }) => {
        expect(suggestSecret(key)).toBe(secret);
    },
);

test('offers only the keys nothing else fills', () => {
    expect(
        fillableKeys(
            [
                'APP_NAME',
                'DATABASE_URL',
                'RAILS_MASTER_KEY',
                'PORT',
                'MAIL_HOST',
            ],
            ['DATABASE_URL'],
            ['RAILS_MASTER_KEY'],
        ),
    ).toEqual(['APP_NAME', 'MAIL_HOST']);
});
