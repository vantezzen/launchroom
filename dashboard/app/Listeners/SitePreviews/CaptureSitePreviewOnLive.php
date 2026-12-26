<?php

declare(strict_types=1);

namespace App\Listeners\SitePreviews;

use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Jobs\SitePreviews\CaptureSitePreviewJob;
use App\Models\InstanceSettings;

/**
 * A deployment went live: take its site preview once probation's first
 * minute has passed (D166), so the page has settled.
 */
final class CaptureSitePreviewOnLive
{
    public const int DELAY_SECONDS = 60;

    public function handle(DeploymentStatusChanged $event): void
    {
        if ($event->to !== DeploymentStatus::Active || ! InstanceSettings::current()->site_previews) {
            return;
        }

        dispatch(new CaptureSitePreviewJob($event->deploymentId))->delay(now()->addSeconds(self::DELAY_SECONDS));
    }
}
