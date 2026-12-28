import { expect, test } from 'vite-plus/test';
import { isAddress, startResults } from './start-results';

const repository = (fullName: string, archived = false) =>
    ({ id: fullName, fullName, provider: 'github', archived }) as never;
const template = (id: string, name: string, tagline = '') =>
    ({ id, name, tagline }) as never;
const templates = [
    template('listmonk', 'listmonk', 'Newsletters and mailing lists'),
    template('umami', 'Umami', 'Website analytics without cookies'),
];
const ids = (input: string, repositories: never[] = []) =>
    startResults(input, repositories, templates).map((group) => [
        group.id,
        ...group.results.map((result) => result.id),
    ]);

test('a template is found by its name', () => {
    expect(ids('listmonk')).toEqual([
        ['templates', 'template-listmonk'],
        ['address', 'address-image'],
    ]);
    expect(ids('newsletter')[0]).toEqual(['templates', 'template-listmonk']);
});

test('the better match comes first, an equal one keeps the repository on top', () => {
    expect(ids('umami', [repository('acme/my-umami-fork')])[0][0]).toBe(
        'templates',
    );
    expect(ids('umami', [repository('acme/umami')])[0][0]).toBe('repositories');
});

test('repositories match by name before owner, archived ones not at all', () => {
    expect(
        ids('shop', [
            repository('shop-team/api'),
            repository('acme/shop'),
            repository('acme/shop-old', true),
        ])[0],
    ).toEqual([
        'repositories',
        'repository-acme/shop',
        'repository-shop-team/api',
    ]);
});

test('owner and name are offered as an address on GitHub and as an image', () => {
    expect(ids('acme/shop')).toEqual([
        ['address', 'address-github', 'address-image'],
    ]);
});

test('nothing matches words that are no name', () => {
    expect(ids('not a url at all')).toEqual([]);
    expect(ids('  ')).toEqual([]);
});

test.each([
    ['https://github.com/acme/shop', true],
    ['github.com/acme/shop', true],
    ['git.example.com/shop', true],
    ['git@github.com:acme/shop.git', true],
    ['nginx:alpine', true],
    ['ghcr.io/acme/shop', true],
    ['github.com', false],
    ['nginx', false],
    ['acme/shop', false],
    ['not a url at all', false],
])('%s is an address: %s', (input, expected) => {
    expect(isAddress(input)).toBe(expected);
});
