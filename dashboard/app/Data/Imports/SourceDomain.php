<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A hostname a source service answers on. `generated`: the platform's own
 * address (traefik.me, sslip.io, up.railway.app), dropped because launchroom
 * gives its own. `redirectTo`: another hostname this one redirects to.
 */
final class SourceDomain extends Data
{
    public function __construct(
        public string $hostname,
        public bool $generated = false,
        public ?string $redirectTo = null,
        /** The source redirects www.<hostname> here. */
        public bool $www = false,
        /** Served under this path prefix only ('/' or null: the whole domain). */
        public ?string $path = null,
        /** The container port it routes to, when not the service's port. */
        public ?int $port = null,
        /** The source hosts the domain's DNS (the cutover says where to change it). */
        public bool $dnsAtSource = false,
        /** Compose stacks: the stack's service it routes to. */
        public ?string $composeService = null,
        /**
         * Response headers the source sets on every path of this domain
         * (D127 `domains.headers`; already checked against the header grammar).
         *
         * @var array<string, string>
         */
        public array $headers = [],
        /**
         * The source's DNS records for this name when it hosts the zone
         * (`ALIAS @ cname.vercel-dns-017.com`), for the cutover hint.
         *
         * @var list<string>
         */
        public array $sourceRecords = [],
    ) {}
}
