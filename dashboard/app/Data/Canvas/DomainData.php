<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Domains\CertificateData;
use App\Data\Domains\DnsCheckData;
use App\Data\Domains\DomainBotCheckData;
use App\Data\Domains\DomainHeaderData;
use App\Data\Domains\DomainPathData;
use App\Data\Domains\DomainRateLimitData;
use App\Data\Domains\DomainRedirectData;
use App\Enums\Dns\DnsSetupOffer;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsProvider;
use Spatie\LaravelData\Data;

final class DomainData extends Data
{
    /**
     * @param  list<DnsRecordData>  $dnsRecords  what to point at us (custom domains only)
     * @param  list<DomainHeaderData>  $headers
     * @param  list<string>  $allowFrom
     * @param  list<DomainPathData>  $paths
     */
    public function __construct(
        public string $id,
        public string $hostname,
        public DomainKind $kind,
        public ?string $redirectTo,
        /** Reported by the edges (null: no report yet). */
        public ?CertificateData $certificate,
        public array $dnsRecords,
        /** Not live yet: added or changed since the last deploy. */
        public bool $staged,
        public bool $canDelete,
        /** Custom domains: the latest live DNS check (null before the first one). */
        public ?DnsCheckData $verification = null,
        /** Custom domains: `www.<hostname>` redirects here. */
        public bool $wwwRedirect = false,
        /**
         * Custom domains may point here (the service's generated hostname
         * under the platform domain) instead of at the edges' addresses:
         * a CNAME for subdomains, ALIAS/ANAME/CNAME flattening at an apex.
         * Null without a platform domain.
         */
        public ?string $cnameTarget = null,
        /** A zone apex (`example.com`): most DNS hosts allow no CNAME there. */
        public bool $apex = false,
        /** The www redirect toggle applies (custom, not www., not itself a redirect). */
        public bool $canRedirectWww = false,
        /** Custom domains: Strict-Transport-Security once the certificate is issued. */
        public bool $hsts = false,
        /** The HSTS toggle applies (custom, not itself a redirect). */
        public bool $canSetHsts = false,
        /** A "Redirect to URL" domain (D126): no app behind it. */
        public ?DomainRedirectData $redirect = null,
        /** A second port of the service (D127); null: the main port. */
        public ?int $targetPort = null,
        public array $headers = [],
        public array $allowFrom = [],
        public array $paths = [],
        /** The routing editor applies (custom domain, not a www alias). */
        public bool $canRoute = false,
        /** The DNS zone ("example.co.uk"): the last check's, else a guess from the name. */
        public ?string $zone = null,
        /** Where the zone's DNS is managed, from its nameservers (null: unknown). */
        public ?DnsProvider $dnsProvider = null,
        /** Requests per visitor at the edge (D147); null: no limit. */
        public ?DomainRateLimitData $rateLimit = null,
        /** The latest DNS check found Cloudflare's proxy in front (D147). */
        public bool $throughCloudflare = false,
        /** Set up DNS through the team's DNS connection (D156); null: not offered. */
        public ?DnsSetupOffer $dnsSetup = null,
        /** Bot protection at the edge (D158); null: off. */
        public ?DomainBotCheckData $botCheck = null,
    ) {}
}
