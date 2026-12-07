<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/**
 * The imported database an object copy reads URLs from, or a scan reads
 * (protocol URLDatabase, D144): a postgres, mysql or mariadb workload of the
 * server, its own database unless `database` names another.
 */
final class UrlDatabase extends Data
{
    public function __construct(
        public string $engine,
        public string $workload,
        public ?string $database = null,
    ) {}
}
