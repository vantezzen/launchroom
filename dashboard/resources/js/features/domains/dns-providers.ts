/**
 * Where people manage DNS, with what their record form needs (U44, D126):
 * the clicks to the record form, what the Name field wants for the domain
 * itself (`@` or empty) and the provider's own help page. The dashboard
 * detects the provider from the zone's NS records
 * (`DnsCheckData.provider`); a person picks it when that isn't known.
 */

export type DnsProviderKey = App.Enums.Domains.DnsProvider;

export type DnsProviderHelp = {
    name: string;
    /** The clicks to the record form, as the provider labels them. */
    path: string[];
    /** What the Name (or Host) field wants for the domain itself. */
    apexName: '@' | 'empty';
    /** One provider-specific sentence, when there is one that matters. */
    note?: string;
    help: string;
};

export const dnsProviders: Record<DnsProviderKey, DnsProviderHelp> = {
    cloudflare: {
        name: 'Cloudflare',
        path: ['Your domain', 'DNS', 'Records', 'Add record'],
        apexName: '@',
        note: 'Set Proxy status to DNS only (grey cloud) until the domain is live. With the proxy on, set SSL/TLS to Full (strict).',
        help: 'https://developers.cloudflare.com/dns/manage-dns-records/how-to/create-dns-records/',
    },
    godaddy: {
        name: 'GoDaddy',
        path: ['My Products', 'Your domain', 'DNS', 'Add New Record'],
        apexName: '@',
        note: 'GoDaddy often has a "Parked" A record for @. Edit that one instead of adding a second.',
        help: 'https://www.godaddy.com/help/manage-dns-records-680',
    },
    namecheap: {
        name: 'Namecheap',
        path: ['Domain List', 'Manage', 'Advanced DNS', 'Add New Record'],
        apexName: '@',
        note: 'Remove the URL Redirect Record and parking page record for the same host, or they win over yours.',
        help: 'https://www.namecheap.com/support/knowledgebase/article.aspx/434/2237/how-do-i-set-up-host-records-for-a-domain/',
    },
    squarespace: {
        name: 'Squarespace Domains',
        path: ['Domains', 'Your domain', 'DNS', 'Custom records', 'Add record'],
        apexName: '@',
        help: 'https://support.squarespace.com/hc/en-us/articles/360002101888',
    },
    porkbun: {
        name: 'Porkbun',
        path: ['Domain Management', 'Your domain', 'DNS'],
        apexName: 'empty',
        note: 'Delete the default ALIAS and CNAME records Porkbun adds for parking first.',
        help: 'https://kb.porkbun.com/article/54-how-to-manage-dns-records',
    },
    route53: {
        name: 'Amazon Route 53',
        path: ['Hosted zones', 'Your domain', 'Create record'],
        apexName: 'empty',
        help: 'https://docs.aws.amazon.com/Route53/latest/DeveloperGuide/resource-record-sets-creating.html',
    },
    azure: {
        name: 'Azure DNS',
        path: ['DNS zones', 'Your zone', 'Record set'],
        apexName: '@',
        help: 'https://learn.microsoft.com/azure/dns/dns-getstarted-portal',
    },
    digitalocean: {
        name: 'DigitalOcean',
        path: ['Networking', 'Domains', 'Your domain'],
        apexName: '@',
        help: 'https://docs.digitalocean.com/products/networking/dns/how-to/manage-records/',
    },
    hetzner: {
        name: 'Hetzner DNS',
        path: ['DNS Console', 'Your zone', 'Add record'],
        apexName: '@',
        help: 'https://docs.hetzner.com/dns-console/dns/general/dns-overview/',
    },
    ionos: {
        name: 'IONOS',
        path: ['Domains & SSL', 'Your domain', 'DNS', 'Add record'],
        apexName: '@',
        help: 'https://www.ionos.com/help/domains/configuring-your-ip-address/',
    },
    ovh: {
        name: 'OVHcloud',
        path: [
            'Web Cloud',
            'Domain names',
            'Your domain',
            'DNS zone',
            'Add an entry',
        ],
        apexName: 'empty',
        help: 'https://help.ovhcloud.com/csm/en-dns-edit-dns-zone',
    },
    gandi: {
        name: 'Gandi',
        path: ['Domain', 'Your domain', 'DNS records', 'Add record'],
        apexName: '@',
        help: 'https://docs.gandi.net/en/domain_names/common_operations/dns_records.html',
    },
    hostinger: {
        name: 'Hostinger',
        path: ['Domains', 'Your domain', 'DNS / Nameservers', 'DNS records'],
        apexName: '@',
        help: 'https://support.hostinger.com/en/articles/1583249-how-to-manage-dns-records',
    },
    strato: {
        name: 'STRATO',
        path: ['Domains', 'Manage domain', 'DNS', 'A-Record'],
        apexName: 'empty',
        note: 'STRATO edits the A record per domain or subdomain: open the subdomain first for names like www.',
        help: 'https://www.strato.de/faq/domains/',
    },
    namecom: {
        name: 'Name.com',
        path: ['My Domains', 'Your domain', 'Manage DNS Records'],
        apexName: 'empty',
        help: 'https://www.name.com/support/articles/205188538-pointing-your-domain-to-hosting-with-a-records',
    },
    dnsimple: {
        name: 'DNSimple',
        path: ['Domains', 'Your domain', 'DNS', 'Add record'],
        apexName: 'empty',
        help: 'https://support.dnsimple.com/articles/manage-dns-records/',
    },
    netlify: {
        name: 'Netlify DNS',
        path: ['Domains', 'Your domain', 'Add new record'],
        apexName: 'empty',
        help: 'https://docs.netlify.com/domains-https/netlify-dns/dns-records/',
    },
    vercel: {
        name: 'Vercel DNS',
        path: ['Domains', 'Your domain', 'DNS Records'],
        apexName: 'empty',
        help: 'https://vercel.com/docs/domains/managing-dns-records',
    },
    bunny: {
        name: 'bunny.net DNS',
        path: ['DNS', 'Your zone', 'Add record'],
        apexName: 'empty',
        help: 'https://docs.bunny.net/docs/dns-getting-started',
    },
    desec: {
        name: 'deSEC',
        path: ['Domains', 'Your domain', 'Add record set'],
        apexName: 'empty',
        help: 'https://desec.readthedocs.io/en/latest/dns/rrsets.html',
    },
    linode: {
        name: 'Akamai Cloud DNS',
        path: ['Domains', 'Your domain', 'Add an A/AAAA record'],
        apexName: 'empty',
        help: 'https://techdocs.akamai.com/cloud-computing/docs/manage-dns-records',
    },
    vultr: {
        name: 'Vultr DNS',
        path: ['Network', 'DNS', 'Your domain', 'Add record'],
        apexName: 'empty',
        help: 'https://docs.vultr.com/products/network/dns',
    },
    infomaniak: {
        name: 'Infomaniak',
        path: ['Domains', 'Your domain', 'DNS zone', 'Add an entry'],
        apexName: 'empty',
        help: 'https://www.infomaniak.com/en/support/faq/2347',
    },
    transip: {
        name: 'TransIP',
        path: ['Domain', 'Your domain', 'DNS', 'Add'],
        apexName: '@',
        help: 'https://www.transip.eu/knowledgebase/',
    },
};

/** The providers offered as chips when the check couldn't name one. */
export const commonProviders: DnsProviderKey[] = [
    'cloudflare',
    'godaddy',
    'namecheap',
    'squarespace',
    'porkbun',
    'route53',
    'ionos',
    'hetzner',
    'ovh',
    'hostinger',
];

export function isDnsProvider(value: unknown): value is DnsProviderKey {
    return typeof value === 'string' && value in dnsProviders;
}

/**
 * The Name a provider's form wants for a record: `@` or empty for the
 * domain itself, the relative label otherwise.
 */
export function providerRecordName(
    relative: string,
    provider: DnsProviderHelp | null,
): string {
    if (relative === '@' && provider?.apexName === 'empty') {
        return '';
    }

    return relative;
}
