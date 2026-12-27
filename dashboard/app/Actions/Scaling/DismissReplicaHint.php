<?php

declare(strict_types=1);

namespace App\Actions\Scaling;

use App\Events\CanvasChanged;
use App\Models\ServiceInstance;

/**
 * "Dismiss" on the CPU-bound insight (D153): hidden for 30 days
 * (ReplicaHint::DISMISSED_DAYS), also from Needs attention.
 */
final readonly class DismissReplicaHint
{
    public function handle(ServiceInstance $instance): void
    {
        $instance->forceFill(['replica_hint_dismissed_at' => now()])->save();

        CanvasChanged::forInstance($instance);
    }
}
