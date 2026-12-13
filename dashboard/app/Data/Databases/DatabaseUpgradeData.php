<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Data;

/**
 * The upgrade card of a database's Source settings (D148, docs/14 §15):
 * what it runs, the versions it can go to and what the review says about
 * them, why it can't go now, and the latest upgrade.
 *
 * @param  list<string>  $targets  newer major versions, nearest first
 * @param  list<string>  $dependents  the apps that stop while the data is copied
 */
final class DatabaseUpgradeData extends Data
{
    /**
     * @param  list<string>  $targets
     * @param  list<string>  $dependents
     */
    public function __construct(
        public string $engine,
        public string $current,
        public array $targets,
        public ?string $refusal,
        public bool $canManage,
        public string $slug,
        public string $serviceName,
        public string $environmentName,
        public ?int $sizeBytes,
        public ?int $estimateSeconds,
        public array $dependents,
        public bool $backupDestination,
        public ?string $flavour,
        public int $retentionDays,
        public ?DatabaseUpgradeRunData $run,
    ) {}
}
