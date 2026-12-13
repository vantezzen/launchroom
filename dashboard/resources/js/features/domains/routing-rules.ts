import { grammar } from '@/types/grammar.generated';

/**
 * Client-side checks of a domain's routing (D127, docs/09): the same
 * grammar and limits the dashboard and the server check again (rule 5).
 * Each returns the sentence to show under the field, or null when fine.
 */

/** routePathPrefix (protocol vocabulary): segments of unreserved characters. */
const PATH_PREFIX = grammar.routePathPrefix;
/** redirectUrl: http(s), a lowercase hostname, optional port, path and query. */
const REDIRECT_URL = grammar.redirectUrl;
const HEADER_NAME = /^[A-Za-z0-9-]{1,64}$/;
const MAX_HEADER_VALUE = 1024;

/** Response headers a domain can't set (hop-by-hop, cookies, the edge's own). */
export const deniedHeaders = [
    'set-cookie',
    'connection',
    'keep-alive',
    'proxy-authenticate',
    'proxy-authorization',
    'proxy-connection',
    'te',
    'trailer',
    'transfer-encoding',
    'upgrade',
    'content-length',
    'content-encoding',
    'content-type',
    'host',
    'date',
    'location',
    'x-request-id',
];
export const deniedHeaderPrefix = 'x-launchroom-';

export function pathPrefixProblem(prefix: string): string | null {
    const value = prefix.trim();

    if (value === '') {
        return 'Enter a path such as /api.';
    }

    if (!value.startsWith('/')) {
        return 'Start the path with a slash, such as /api.';
    }

    if (value.endsWith('/') && value !== '/') {
        return 'Leave out the slash at the end: /api also matches /api/users.';
    }

    if (value.length > 128 || !PATH_PREFIX.test(value)) {
        return 'Use letters, digits and . _ ~ - between slashes, up to 128 characters.';
    }

    if (
        value.split('/').some((segment) => segment === '.' || segment === '..')
    ) {
        return 'A path can’t contain . or .. segments.';
    }

    return null;
}

export function redirectUrlProblem(url: string): string | null {
    const value = url.trim();

    if (value === '') {
        return 'Enter the address to redirect to.';
    }

    if (!/^https?:\/\//i.test(value)) {
        return 'Start with https:// (or http://).';
    }

    if (value.length > 2048 || !REDIRECT_URL.test(value)) {
        return 'Enter a full address such as https://new-site.com/blog, in lowercase, without spaces or { }.';
    }

    return null;
}

export function headerNameProblem(name: string): string | null {
    const value = name.trim();

    if (value === '') {
        return 'Enter a header name.';
    }

    if (!HEADER_NAME.test(value)) {
        return 'Use letters, digits and dashes, up to 64 characters.';
    }

    const lower = value.toLowerCase();

    if (lower.startsWith(deniedHeaderPrefix)) {
        return 'Headers starting with X-Launchroom- are set by launchroom.';
    }

    if (deniedHeaders.includes(lower)) {
        return lower === 'set-cookie'
            ? 'Cookies come from your app, not from the domain.'
            : `${value} is controlled by the server and the browser connection.`;
    }

    return null;
}

export function headerValueProblem(value: string): string | null {
    if (value.length > MAX_HEADER_VALUE) {
        return `Keep the value under ${MAX_HEADER_VALUE} characters.`;
    }

    if (/[{}]/.test(value)) {
        return 'A value can’t contain { or }.';
    }

    // eslint-disable-next-line no-control-regex
    if (/[\u0000-\u0008\u000a-\u001f\u007f]/.test(value)) {
        return 'A value can’t contain line breaks or control characters.';
    }

    return null;
}

const REFUSED_V4: [number, number][] = [
    [0x00000000, 8], // 0.0.0.0/8
    [0xa9fe0000, 16], // 169.254.0.0/16
    [0xe0000000, 3], // 224.0.0.0/3
];

function parseV4(ip: string): number | null {
    const parts = ip.split('.');

    if (parts.length !== 4) {
        return null;
    }

    let out = 0;

    for (const part of parts) {
        if (!/^(?:0|[1-9][0-9]{0,2})$/.test(part) || Number(part) > 255) {
            return null;
        }

        out = out * 256 + Number(part);
    }

    return out;
}

function maskV4(value: number, bits: number): number {
    return bits === 0
        ? 0
        : Number((BigInt(value) >> BigInt(32 - bits)) << BigInt(32 - bits));
}

function parseV6(ip: string): bigint | null {
    if (!/^[0-9a-f:]+$/i.test(ip) || ip.split('::').length > 2) {
        return null;
    }

    const [head, tail] = ip.includes('::') ? ip.split('::') : [ip, null];
    const left = head === '' ? [] : head.split(':');
    const right = tail === null || tail === '' ? [] : tail.split(':');
    const missing = 8 - left.length - right.length;

    if ((tail === null && missing !== 0) || (tail !== null && missing < 1)) {
        return null;
    }

    const groups = [
        ...left,
        ...Array(tail === null ? 0 : missing).fill('0'),
        ...right,
    ];

    if (groups.some((group) => !/^[0-9a-f]{1,4}$/i.test(group))) {
        return null;
    }

    return groups.reduce(
        (acc, group) => (acc << 16n) | BigInt(parseInt(group, 16)),
        0n,
    );
}

function maskV6(value: bigint, bits: number): bigint {
    return bits === 0
        ? 0n
        : (value >> BigInt(128 - bits)) << BigInt(128 - bits);
}

function formatV6(value: bigint): string {
    const groups = Array.from({ length: 8 }, (_, i) =>
        Number((value >> BigInt((7 - i) * 16)) & 0xffffn).toString(16),
    );
    // The longest run of zero groups (2+) becomes "::", like inet_ntop.
    let best = -1;
    let bestLength = 1;

    for (let i = 0; i < 8;) {
        if (groups[i] !== '0') {
            i++;
            continue;
        }

        let j = i;

        while (j < 8 && groups[j] === '0') {
            j++;
        }

        if (j - i > bestLength) {
            best = i;
            bestLength = j - i;
        }

        i = j;
    }

    if (best < 0) {
        return groups.join(':');
    }

    return `${groups.slice(0, best).join(':')}::${groups.slice(best + bestLength).join(':')}`;
}

/**
 * An allowed network in canonical form ("203.0.113.7" → "203.0.113.7/32"),
 * the grammar of AccessPrefix (docs/09 R39): an address or a canonical
 * range, IPv4 no wider than /8, IPv6 no wider than /32, never unspecified,
 * link-local or multicast. Returns the problem sentence instead when it
 * isn't allowed.
 */
export function normalizeAllowFrom(
    input: string,
): { prefix: string } | { problem: string } {
    const value = input.trim();

    if (value === '') {
        return {
            problem:
                'Enter an address such as 203.0.113.7 or a range such as 203.0.113.0/24.',
        };
    }

    const [ip, bitsText, extra] = value.split('/');

    if (
        extra !== undefined ||
        (bitsText !== undefined && !/^[0-9]{1,3}$/.test(bitsText))
    ) {
        return {
            problem: 'Write a range as address/size, such as 203.0.113.0/24.',
        };
    }

    const v4 = parseV4(ip);

    if (v4 !== null) {
        const bits = bitsText === undefined ? 32 : Number(bitsText);

        if (bits > 32 || bits < 8) {
            return { problem: 'An IPv4 range can be at most /8 wide.' };
        }

        if (maskV4(v4, bits) !== v4) {
            const masked = maskV4(v4, bits);
            const start = [24, 16, 8, 0]
                .map((shift) => (masked >>> shift) & 255)
                .join('.');

            return { problem: `This range starts at ${start}/${bits}.` };
        }

        if (
            REFUSED_V4.some(
                ([net, size]) =>
                    maskV4(v4, Math.min(bits, size)) ===
                    maskV4(net, Math.min(bits, size)),
            )
        ) {
            return {
                problem:
                    'Local, link-local and multicast addresses can’t be allowed.',
            };
        }

        return { prefix: `${ip}/${bits}` };
    }

    const v6 = parseV6(ip.toLowerCase());

    if (v6 === null) {
        return {
            problem: 'Enter an IPv4 or IPv6 address, such as 203.0.113.7.',
        };
    }

    const bits = bitsText === undefined ? 128 : Number(bitsText);

    if (bits > 128 || bits < 32) {
        return { problem: 'An IPv6 range can be at most /32 wide.' };
    }

    if (maskV6(v6, bits) !== v6) {
        return {
            problem: `This range starts at ${formatV6(maskV6(v6, bits))}/${bits}.`,
        };
    }

    const refused: [bigint, number][] = [
        [0xfe80n << 112n, 10],
        [0xffn << 120n, 8],
        [0n, 128],
        [0xffffn << 32n, 96],
    ];

    if (
        refused.some(
            ([net, size]) =>
                maskV6(v6, Math.min(bits, size)) ===
                maskV6(net, Math.min(bits, size)),
        )
    ) {
        return {
            problem:
                'Local, link-local and multicast addresses can’t be allowed.',
        };
    }

    return { prefix: `${formatV6(v6)}/${bits}` };
}

/** A rate limit rule as the form edits it: an empty prefix is the whole domain. */
export type RateLimitRuleDraft = {
    prefix: string;
    requests: number;
    windowSeconds: number;
    /** The form shows the number fields even when they match a preset. */
    custom?: boolean;
};

/** The windows the editor offers (D147). */
export const RATE_LIMIT_WINDOWS: { seconds: number; label: string }[] = [
    { seconds: 10, label: '10 seconds' },
    { seconds: 60, label: 'minute' },
    { seconds: 600, label: '10 minutes' },
    { seconds: 3600, label: 'hour' },
];

/** Starting points for a rule; anything else is Custom. */
export const RATE_LIMIT_PRESETS: {
    id: string;
    label: string;
    requests: number;
    windowSeconds: number;
}[] = [
    {
        id: 'forms',
        label: 'Sign-in and forms',
        requests: 10,
        windowSeconds: 60,
    },
    { id: 'api', label: 'API', requests: 300, windowSeconds: 60 },
    { id: 'site', label: 'Whole site', requests: 600, windowSeconds: 60 },
];

export function ratePreset(rule: {
    requests: number;
    windowSeconds: number;
}): string {
    return (
        RATE_LIMIT_PRESETS.find(
            (preset) =>
                preset.requests === rule.requests &&
                preset.windowSeconds === rule.windowSeconds,
        )?.id ?? 'custom'
    );
}

/** "10 per minute", "300 per 10 seconds". */
export function rateText(rule: {
    requests: number;
    windowSeconds: number;
}): string {
    const window =
        RATE_LIMIT_WINDOWS.find((w) => w.seconds === rule.windowSeconds)
            ?.label ?? `${rule.windowSeconds} seconds`;

    return `${rule.requests.toLocaleString('en-US')} per ${window}`;
}

/** An empty prefix or "/" is the whole domain; anything else must be a path prefix. */
export function rateRulePrefixProblem(prefix: string): string | null {
    const value = prefix.trim();

    return value === '' || value === '/' ? null : pathPrefixProblem(value);
}

export function rateRequestsProblem(
    requests: number,
    max: number,
): string | null {
    return Number.isInteger(requests) && requests >= 1 && requests <= max
        ? null
        : `Allow 1 to ${max.toLocaleString('en-US')} requests.`;
}
