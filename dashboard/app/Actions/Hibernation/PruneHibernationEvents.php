<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Models\Hibernation\HibernationEvent;

/**
 * Deletes hibernation events older than 30 days (docs/24 §12).
 */
final readonly class PruneHibernationEvents
{
    public function handle(): int
    {
        $deleted = HibernationEvent::query()->where('at', '<', now()->subDays(HibernationEvent::RETENTION_DAYS))->delete();

        return is_int($deleted) ? $deleted : 0;
    }
}
