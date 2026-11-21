<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Models\ServiceInstance;

/**
 * "Dismiss" on the hibernation recommendation (docs/24 §13.6): it doesn't
 * come back for 90 days.
 */
final readonly class DismissHibernationRecommendation
{
    public function handle(ServiceInstance $instance): void
    {
        $instance->forceFill(['hibernation_recommendation_dismissed_at' => now()])->save();
    }
}
