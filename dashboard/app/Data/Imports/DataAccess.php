<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\DataUnlock;
use Spatie\LaravelData\Data;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * How a database's data can be read from outside the source (docs/25 §4.1).
 */
final class DataAccess extends Data
{
    /**
     * @param  list<SourceBackupFile>  $backups  newest first
     * @param  list<string>|null  $allowList
     */
    public function __construct(
        /** Vault ref of a connection URL a launchroom server can dump from, with credentials. */
        public ?string $url = null,
        /** The URL's address is reachable from the internet now. */
        public bool $public = false,
        /** What the user does at the source to make it reachable. */
        public ?DataUnlock $unlock = null,
        public array $backups = [],
        /**
         * The addresses (CIDRs) the source lets in, when it keeps an allow
         * list in front of the database (Render); null when it has none.
         * `public` is then true only when the list lets every address in.
         */
        public ?array $allowList = null,
    ) {}

    /**
     * The database is open to the internet, or its allow list lets every
     * one of $ips in (at least one). Used for the servers a copy may run on.
     *
     * @param  list<string>  $ips
     */
    public function letsIn(array $ips): bool
    {
        return $this->public || ($this->allowList !== null && $ips !== [] && array_all($ips, $this->allows(...)));
    }

    /** The allow list lets $ip in (true when the source keeps no list). */
    public function allows(string $ip): bool
    {
        return $this->allowList === null || array_any($this->allowList, static fn (string $cidr): bool => IpUtils::checkIp($ip, $cidr));
    }
}
