<?php

declare(strict_types=1);

namespace App\Actions\Recoveries;

use App\Enums\Recoveries\RecoveryStatus;
use App\Models\Recoveries\Recovery;

/**
 * Deletes recovery stories older than 30 days, and watches that never
 * turned into one within a day (D167).
 */
final readonly class PruneRecoveries
{
    public function handle(): int
    {
        $old = Recovery::query()->where('started_at', '<', now()->subDays(Recovery::RETENTION_DAYS))->delete();
        $stale = Recovery::query()
            ->whereIn('status', array_map(static fn (RecoveryStatus $status): string => $status->value, RecoveryStatus::open()))
            ->where('started_at', '<', now()->subDay())
            ->delete();

        return (is_int($old) ? $old : 0) + (is_int($stale) ? $stale : 0);
    }
}
