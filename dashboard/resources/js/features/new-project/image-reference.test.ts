import { readFileSync } from 'node:fs';
import { expect, test } from 'vite-plus/test';
import {
    looksComplete,
    parseImageReference,
    shortImageName,
    startKind,
} from './image-reference';

const vectors = JSON.parse(
    readFileSync(
        new URL(
            '../../../../tests/Fixtures/image-reference-vectors.json',
            import.meta.url,
        ),
        'utf8',
    ),
) as {
    input: string;
    canonical: string | null;
    start: 'image' | 'repository' | null;
}[];

test.each(vectors)(
    'parseImageReference($input) matches ImageReference::tryParse',
    (vector) => {
        expect(parseImageReference(vector.input)?.canonical ?? null).toBe(
            vector.canonical,
        );
    },
);

test.each(vectors)('startKind($input) is $start', (vector) => {
    expect(startKind(vector.input)).toBe(vector.start);
});

test('reads the registry only once the reference looks finished', () => {
    expect(looksComplete('nginx')).toBe(false);
    expect(looksComplete('github')).toBe(false);
    expect(looksComplete('nginx:alpine')).toBe(true);
    expect(looksComplete('owner/app')).toBe(true);
    expect(looksComplete('nginx:')).toBe(false);
});

test('names images the way people write them', () => {
    const name = (input: string) => shortImageName(parseImageReference(input)!);

    expect(name('nginx:alpine')).toBe('nginx:alpine');
    expect(name('docker.io/library/nginx')).toBe('nginx');
    expect(name('louislam/uptime-kuma:1')).toBe('louislam/uptime-kuma:1');
    expect(name('ghcr.io/owner/app')).toBe('ghcr.io/owner/app');
});
