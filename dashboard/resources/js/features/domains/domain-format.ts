/**
 * Pure helpers of the domain screens (U44, D126): the DNS zone and the
 * relative record name a registrar's form asks for, the DNS check in one
 * sentence, middle truncation for long hostnames.
 */

/**
 * Second-level labels under which registrars sell names (`shop.co.uk`):
 * a fallback until the DNS check has found the real zone from its NS
 * records.
 */
const SECOND_LEVEL = new Set([
    'co.uk',
    'org.uk',
    'me.uk',
    'ac.uk',
    'com.au',
    'net.au',
    'org.au',
    'co.nz',
    'co.jp',
    'co.za',
    'com.br',
    'com.mx',
    'com.tr',
    'com.cn',
    'co.in',
    'co.kr',
    'com.sg',
    'com.ar',
    'co.il',
]);

/** The zone a name probably lives in: `shop.example.com` → `example.com`. */
export function guessZone(hostname: string): string {
    const labels = hostname.toLowerCase().replace(/\.$/, '').split('.');
    const tail = labels.slice(-2).join('.');
    const take = SECOND_LEVEL.has(tail) && labels.length > 2 ? 3 : 2;

    return labels.slice(-take).join('.');
}

/**
 * The record name relative to its zone, the way most DNS providers ask for
 * it: `@` for the zone itself, `www` for `www.example.com`.
 */
export function relativeName(name: string, zone: string): string {
    const host = name.toLowerCase().replace(/\.$/, '');
    const apex = zone.toLowerCase().replace(/\.$/, '');

    if (host === apex) {
        return '@';
    }

    return host.endsWith(`.${apex}`) ? host.slice(0, -(apex.length + 1)) : host;
}

/** `1.2.3.4` is an A record, `2001:db8::1` an AAAA record. */
export function addressType(address: string): 'A' | 'AAAA' {
    return address.includes(':') ? 'AAAA' : 'A';
}

function list(items: string[]): string {
    if (items.length <= 1) {
        return items.join('');
    }

    return `${items.slice(0, -1).join(', ')} and ${items[items.length - 1]}`;
}

/**
 * What the DNS check saw and what it wanted, as one or two plain
 * sentences: "We looked up example.com and found A 1.2.3.4. It should
 * point to 5.6.7.8." Null when there is nothing to compare.
 */
export function lookupSentence(check: {
    hostname: string;
    addresses: string[];
    expected: string[];
    cname: string | null;
}): string | null {
    const found = [
        ...(check.cname ? [`CNAME ${check.cname.replace(/\.$/, '')}`] : []),
        ...check.addresses
            .slice(0, 3)
            .map((address) => `${addressType(address)} ${address}`),
    ];
    const expected = check.expected.slice(0, 3);
    const wanted =
        expected.length > 0 ? ` It should point to ${list(expected)}.` : '';

    if (found.length === 0) {
        return expected.length > 0
            ? `We looked up ${check.hostname} and found no record yet.${wanted}`
            : null;
    }

    return `We looked up ${check.hostname} and found ${list(found)}.${wanted}`;
}

/**
 * `a-very-long-preview-name.shop.example.com` → `a-very-lo…example.com`:
 * keeps the start and the end, where names differ and where the domain is.
 */
export function middleTruncate(text: string, max: number): string {
    if (text.length <= max || max < 5) {
        return text;
    }

    const keep = max - 1;
    const tail = Math.ceil(keep / 2);
    const head = keep - tail;

    return `${text.slice(0, head)}…${text.slice(text.length - tail)}`;
}
