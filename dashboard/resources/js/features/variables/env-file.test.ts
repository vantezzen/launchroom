import { readFileSync } from 'node:fs';
import { expect, test } from 'vite-plus/test';
import { parseEnvFile } from './env-file';
import type { EnvFile } from './env-file';

const vectors = JSON.parse(
    readFileSync(
        new URL(
            '../../../../tests/Fixtures/env-file-vectors.json',
            import.meta.url,
        ),
        'utf8',
    ),
) as ({ name: string; content: string } & EnvFile)[];

test.each(vectors)(
    '$name parses like EnvFileParser::parse',
    ({ content, entries, errors, warnings }) => {
        expect(parseEnvFile(content)).toEqual({ entries, errors, warnings });
    },
);
