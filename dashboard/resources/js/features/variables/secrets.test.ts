import { readFileSync } from 'node:fs';
import { expect, test } from 'vite-plus/test';
import { suggestSecret } from './secrets';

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
