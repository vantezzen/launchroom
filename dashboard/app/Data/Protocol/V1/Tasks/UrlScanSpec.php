<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/**
 * The read-only URL scan of an object copy (protocol URLScanSpec, D144):
 * how many values of each text column of `database` start with each of
 * `prefixes`. launchroomd writes the queries; nothing is changed.
 */
final class UrlScanSpec extends Data
{
    /**
     * @param  list<string>  $prefixes
     */
    public function __construct(
        public UrlDatabase $database,
        public array $prefixes,
    ) {}
}
