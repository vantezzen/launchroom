<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Data\Protocol\V1\StaticSiteStatus;
use Spatie\LaravelData\Data;

/**
 * An edge's latest report of its static sites (`servers.static_sites`, D149):
 * Report.staticSites keyed by site id, replaced by every current report.
 * AdvanceDeployment waits for a static deployment's site to be ready here.
 */
final class StaticSitesReportData extends Data
{
    /**
     * @param  array<string, StaticSiteStatus>  $sites
     */
    public function __construct(
        public array $sites = [],
    ) {}

    /**
     * @param  list<StaticSiteStatus>  $statuses
     */
    public static function of(array $statuses): self
    {
        $sites = [];

        foreach ($statuses as $status) {
            $sites[$status->id] = $status;
        }

        ksort($sites);

        return new self($sites);
    }

    public function site(string $id): ?StaticSiteStatus
    {
        return $this->sites[$id] ?? null;
    }
}
