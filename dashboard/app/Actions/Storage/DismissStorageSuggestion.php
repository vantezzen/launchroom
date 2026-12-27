<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Storage\StorageSituation;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageSuggestionDismissal;
use App\Models\User;
use App\Queries\Storage\StorageSuggestions;

/**
 * "Dismiss" on a storage suggestion (D170). How full things are now is
 * measured here, not taken from the request.
 */
final readonly class DismissStorageSuggestion
{
    public function __construct(
        private StorageSuggestions $suggestions,
    ) {}

    public function handle(ServiceInstance $instance, User $user): void
    {
        $now = $this->suggestions->situation($instance, dismissed: true);

        // Gone in the meantime: nothing to dismiss.
        if (! $now instanceof StorageSituation) {
            return;
        }

        StorageSuggestionDismissal::query()->updateOrCreate(['service_instance_id' => $instance->id], [
            'team_id' => $instance->team_id,
            'server_id' => $now->server->id,
            'storage_id' => $now->storage?->id,
            'data_bytes' => $now->dataBytes,
            'total_bytes' => $now->totalBytes,
            'free_bytes' => $now->freeBytes,
            'dismissed_by' => $user->id,
        ]);
    }
}
