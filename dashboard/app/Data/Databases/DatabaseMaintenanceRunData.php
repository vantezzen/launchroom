<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\DaemonTaskStatus;
use App\Enums\Databases\MaintenanceAction;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** The newest cleanup of a database: running, failed or done (D169). */
final class DatabaseMaintenanceRunData extends Data
{
    public function __construct(
        public string $id,
        public DaemonTaskStatus $status,
        public MaintenanceAction $action,
        /** `public.events`, null for the whole database. */
        public ?string $table,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public bool $cancelling,
        public ?int $beforeBytes,
        public ?int $afterBytes,
        /** Why it failed, in plain words. */
        public ?string $message,
    ) {}
}
