<?php

declare(strict_types=1);

namespace App\Enums\Domains;

/**
 * Where a domain's DNS is managed, recognised from its zone's nameservers
 * (App\Services\Dns\DnsZones, docs/05 §5). The domains section shows that
 * provider's own steps for adding a record; display only, never routing.
 */
enum DnsProvider: string
{
    case Cloudflare = 'cloudflare';
    case GoDaddy = 'godaddy';
    case Namecheap = 'namecheap';
    case Squarespace = 'squarespace';
    case Porkbun = 'porkbun';
    case Route53 = 'route53';
    case Azure = 'azure';
    case DigitalOcean = 'digitalocean';
    case Hetzner = 'hetzner';
    case Ionos = 'ionos';
    case Ovh = 'ovh';
    case Gandi = 'gandi';
    case Hostinger = 'hostinger';
    case Strato = 'strato';
    case NameCom = 'namecom';
    case Dnsimple = 'dnsimple';
    case Netlify = 'netlify';
    case Vercel = 'vercel';
    case Bunny = 'bunny';
    case Desec = 'desec';
    case Linode = 'linode';
    case Vultr = 'vultr';
    case Infomaniak = 'infomaniak';
    case TransIp = 'transip';

    public function label(): string
    {
        return match ($this) {
            self::Cloudflare => 'Cloudflare',
            self::GoDaddy => 'GoDaddy',
            self::Namecheap => 'Namecheap',
            self::Squarespace => 'Squarespace',
            self::Porkbun => 'Porkbun',
            self::Route53 => 'Amazon Route 53',
            self::Azure => 'Azure DNS',
            self::DigitalOcean => 'DigitalOcean',
            self::Hetzner => 'Hetzner',
            self::Ionos => 'IONOS',
            self::Ovh => 'OVHcloud',
            self::Gandi => 'Gandi',
            self::Hostinger => 'Hostinger',
            self::Strato => 'STRATO',
            self::NameCom => 'Name.com',
            self::Dnsimple => 'DNSimple',
            self::Netlify => 'Netlify',
            self::Vercel => 'Vercel',
            self::Bunny => 'Bunny DNS',
            self::Desec => 'deSEC',
            self::Linode => 'Akamai Linode',
            self::Vultr => 'Vultr',
            self::Infomaniak => 'Infomaniak',
            self::TransIp => 'TransIP',
        };
    }

    /**
     * The provider behind a nameserver host ("lara.ns.cloudflare.com"), or
     * null when it isn't one we have steps for.
     */
    public static function fromNameserver(string $nameserver): ?self
    {
        $host = strtolower(rtrim($nameserver, '.'));

        foreach (self::SUFFIXES as $suffix => $provider) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return self::from($provider);
            }
        }

        // AWS uses one nameserver domain per TLD (awsdns-12.org, awsdns-34.co.uk, …).
        if (preg_match('/\.awsdns-[0-9]{2}\.[a-z.]+$/D', $host) === 1) {
            return self::Route53;
        }

        return null;
    }

    /**
     * Nameserver domains by provider.
     */
    private const array SUFFIXES = [
        'ns.cloudflare.com' => 'cloudflare',
        'domaincontrol.com' => 'godaddy',
        'registrar-servers.com' => 'namecheap',
        'squarespacedns.com' => 'squarespace',
        'porkbun.com' => 'porkbun',
        'azure-dns.com' => 'azure',
        'azure-dns.net' => 'azure',
        'azure-dns.org' => 'azure',
        'azure-dns.info' => 'azure',
        'digitalocean.com' => 'digitalocean',
        'hetzner.com' => 'hetzner',
        'hetzner.de' => 'hetzner',
        'your-server.de' => 'hetzner',
        'second-ns.de' => 'hetzner',
        'second-ns.com' => 'hetzner',
        'ui-dns.com' => 'ionos',
        'ui-dns.de' => 'ionos',
        'ui-dns.org' => 'ionos',
        'ui-dns.biz' => 'ionos',
        'ovh.net' => 'ovh',
        'ovh.ca' => 'ovh',
        'anycast.me' => 'ovh',
        'gandi.net' => 'gandi',
        'dns-parking.com' => 'hostinger',
        'hostinger.com' => 'hostinger',
        'stratoserver.net' => 'strato',
        'strato.de' => 'strato',
        'name.com' => 'namecom',
        'dnsimple.com' => 'dnsimple',
        'dnsimple-edge.net' => 'dnsimple',
        'nsone.net' => 'netlify',
        'netlify.com' => 'netlify',
        'vercel-dns.com' => 'vercel',
        'bunny.net' => 'bunny',
        'desec.io' => 'desec',
        'desec.org' => 'desec',
        'linode.com' => 'linode',
        'vultr.com' => 'vultr',
        'infomaniak.ch' => 'infomaniak',
        'transip.net' => 'transip',
        'transip.nl' => 'transip',
        'transip.eu' => 'transip',
    ];
}
