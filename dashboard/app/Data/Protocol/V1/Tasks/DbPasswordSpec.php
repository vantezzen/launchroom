<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Sealed;
use App\Enums\DaemonTaskType;

/**
 * Makes a password the one a managed database's own login signs in with
 * (protocol DbPasswordSpec, D180). Both passwords are sealed at lease time.
 * Pinned: its creator checks the server's `dbPassword` feature.
 */
final class DbPasswordSpec extends TaskSpec
{
    public function __construct(
        public string $workload,
        public string $engine,
        public ?bool $keepOther = null,
        public ?Sealed $password = null,
        public ?Sealed $other = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::DbPassword;
    }
}
