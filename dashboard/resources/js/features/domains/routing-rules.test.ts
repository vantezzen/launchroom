import { expect, test } from 'vite-plus/test';
import {
    headerNameProblem,
    headerValueProblem,
    normalizeAllowFrom,
    pathPrefixProblem,
    ratePreset,
    rateRequestsProblem,
    rateRulePrefixProblem,
    rateText,
    redirectUrlProblem,
} from './routing-rules';

test('path prefixes follow routePathPrefix', () => {
    expect(pathPrefixProblem('/api')).toBeNull();
    expect(pathPrefixProblem('/api/v1')).toBeNull();
    expect(pathPrefixProblem('api')).not.toBeNull();
    expect(pathPrefixProblem('/api/')).not.toBeNull();
    expect(pathPrefixProblem('/api/../admin')).not.toBeNull();
    expect(pathPrefixProblem('/a/./b')).not.toBeNull();
    expect(pathPrefixProblem('/{x}')).not.toBeNull();
    expect(pathPrefixProblem('/a b')).not.toBeNull();
    expect(pathPrefixProblem(`/${'a'.repeat(128)}`)).not.toBeNull();
});

test('redirect targets are full lowercase http(s) URLs without braces', () => {
    expect(redirectUrlProblem('https://new-site.com')).toBeNull();
    expect(redirectUrlProblem('https://new-site.com/blog?ref=old')).toBeNull();
    expect(redirectUrlProblem('http://shop.example.co.uk:8443/x')).toBeNull();
    expect(redirectUrlProblem('new-site.com')).not.toBeNull();
    expect(redirectUrlProblem('ftp://new-site.com')).not.toBeNull();
    expect(redirectUrlProblem('https://New-Site.com')).not.toBeNull();
    expect(redirectUrlProblem('https://site.com/{path}')).not.toBeNull();
    expect(redirectUrlProblem('https://site.com/#top')).not.toBeNull();
    expect(redirectUrlProblem('javascript:alert(1)')).not.toBeNull();
});

test('header names refuse the deny-list case-insensitively', () => {
    expect(headerNameProblem('Cache-Control')).toBeNull();
    expect(headerNameProblem('Access-Control-Allow-Origin')).toBeNull();
    expect(headerNameProblem('set-cookie')).not.toBeNull();
    expect(headerNameProblem('Transfer-Encoding')).not.toBeNull();
    expect(headerNameProblem('X-Launchroom-Ray')).not.toBeNull();
    expect(headerNameProblem('X Bad')).not.toBeNull();
    expect(headerValueProblem('max-age=3600')).toBeNull();
    expect(headerValueProblem('{env.SECRET}')).not.toBeNull();
    expect(headerValueProblem('a\nb')).not.toBeNull();
});

test('allowed networks normalise like AccessPrefix', () => {
    expect(normalizeAllowFrom('203.0.113.7')).toEqual({
        prefix: '203.0.113.7/32',
    });
    expect(normalizeAllowFrom('203.0.113.0/24')).toEqual({
        prefix: '203.0.113.0/24',
    });
    expect(normalizeAllowFrom('203.0.113.7/24')).toEqual({
        problem: 'This range starts at 203.0.113.0/24.',
    });
    expect(normalizeAllowFrom('10.0.0.0/7')).toHaveProperty('problem');
    expect(normalizeAllowFrom('169.254.169.254')).toHaveProperty('problem');
    expect(normalizeAllowFrom('224.0.0.1')).toHaveProperty('problem');
    expect(normalizeAllowFrom('2001:db8::1')).toEqual({
        prefix: '2001:db8::1/128',
    });
    expect(normalizeAllowFrom('2001:DB8:0:0::/48')).toEqual({
        prefix: '2001:db8::/48',
    });
    expect(normalizeAllowFrom('2001:db8::/16')).toHaveProperty('problem');
    expect(normalizeAllowFrom('fe80::1')).toHaveProperty('problem');
    expect(normalizeAllowFrom('nonsense')).toHaveProperty('problem');
});

test('rate limit rules (D147)', () => {
    expect(rateRulePrefixProblem('')).toBeNull();
    expect(rateRulePrefixProblem('/')).toBeNull();
    expect(rateRulePrefixProblem('/login')).toBeNull();
    expect(rateRulePrefixProblem('login')).not.toBeNull();
    expect(rateRulePrefixProblem('/a/../b')).not.toBeNull();
    expect(rateRequestsProblem(10, 100000)).toBeNull();
    expect(rateRequestsProblem(0, 100000)).not.toBeNull();
    expect(rateRequestsProblem(100001, 100000)).not.toBeNull();
    expect(rateRequestsProblem(Number.NaN, 100000)).not.toBeNull();
    expect(ratePreset({ requests: 10, windowSeconds: 60 })).toBe('forms');
    expect(ratePreset({ requests: 11, windowSeconds: 60 })).toBe('custom');
    expect(rateText({ requests: 1200, windowSeconds: 600 })).toBe(
        '1,200 per 10 minutes',
    );
});
