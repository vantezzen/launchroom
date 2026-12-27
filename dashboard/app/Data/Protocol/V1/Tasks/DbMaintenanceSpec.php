<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonTaskType;
use App\Enums\Databases\MaintenanceAction;

/**
 * Measures a managed database's tables or cleans them up (protocol
 * DbMaintenanceSpec, D169). Names the action only: launchroomd owns the
 * SQL. Pinned: its creator checks the server's `dbMaintenance` feature.
 */
final class DbMaintenanceSpec extends TaskSpec
{
    public function __construct(
        public string $workload,
        public string $engine,
        public MaintenanceAction $action,
        public ?TableRef $table = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::DbMaintenance;
    }
}
