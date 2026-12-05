import { expect, test } from 'vite-plus/test';
import {
    guessZone,
    lookupSentence,
    middleTruncate,
    relativeName,
} from './domain-format';

test('guesses the zone, also under second-level registries', () => {
    expect(guessZone('shop.example.com')).toBe('example.com');
    expect(guessZone('example.com')).toBe('example.com');
    expect(guessZone('www.shop.co.uk')).toBe('shop.co.uk');
    expect(guessZone('Example.COM.')).toBe('example.com');
});

test('names records relative to their zone', () => {
    expect(relativeName('example.com', 'example.com')).toBe('@');
    expect(relativeName('www.example.com', 'example.com')).toBe('www');
    expect(relativeName('a.b.example.com', 'example.com')).toBe('a.b');
    expect(relativeName('other.org', 'example.com')).toBe('other.org');
});

test('says what the DNS check found in a sentence', () => {
    expect(
        lookupSentence({
            hostname: 'example.com',
            addresses: ['1.2.3.4'],
            expected: ['5.6.7.8'],
            cname: null,
        }),
    ).toBe(
        'We looked up example.com and found A 1.2.3.4. It should point to 5.6.7.8.',
    );
    expect(
        lookupSentence({
            hostname: 'shop.example.com',
            addresses: ['1.2.3.4', '2001:db8::1'],
            expected: ['5.6.7.8', '9.9.9.9'],
            cname: 'old.host.net.',
        }),
    ).toBe(
        'We looked up shop.example.com and found CNAME old.host.net, A 1.2.3.4 and AAAA 2001:db8::1. It should point to 5.6.7.8 and 9.9.9.9.',
    );
    expect(
        lookupSentence({
            hostname: 'example.com',
            addresses: [],
            expected: ['5.6.7.8'],
            cname: null,
        }),
    ).toBe(
        'We looked up example.com and found no record yet. It should point to 5.6.7.8.',
    );
    expect(
        lookupSentence({
            hostname: 'example.com',
            addresses: [],
            expected: [],
            cname: null,
        }),
    ).toBeNull();
});

test('truncates in the middle', () => {
    expect(middleTruncate('short.example.com', 40)).toBe('short.example.com');
    const long = 'a-very-long-preview-name-for-a-branch.shop.example.com';
    const cut = middleTruncate(long, 24);
    expect(cut).toHaveLength(24);
    expect(cut.startsWith('a-very-long')).toBe(true);
    expect(cut.endsWith('example.com')).toBe(true);
    expect(cut).toContain('…');
});
