<?php

declare(strict_types=1);

namespace App\Listeners\Alerts;

use App\Actions\Alerts\QueueDeploymentNews;
use App\Enums\DeploymentStatus;
use App\Events\DeploymentStatusChanged;
use App\Models\Deployment;
use Throwable;

/**
 * A deployment went live: channels that subscribed to deploy news hear
 * about it (D124). A listener never changes the deployment's outcome, so
 * failures are reported, not thrown.
 */
final readonly class SendDeploymentNews
{
    public function __construct(
        private QueueDeploymentNews $news,
    ) {}

    public function handle(DeploymentStatusChanged $event): void
    {
        if ($event->to !== DeploymentStatus::Active) {
            return;
        }

        try {
            $deployment = Deployment::query()->whereKey($event->deploymentId)->first();

            if ($deployment instanceof Deployment) {
                $this->news->handle($deployment);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
