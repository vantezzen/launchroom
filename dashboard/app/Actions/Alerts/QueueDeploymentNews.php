<?php

declare(strict_types=1);

namespace App\Actions\Alerts;

use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentKind;
use App\Jobs\Alerts\DeliverAlertJob;
use App\Models\Alerts\AlertChannel;
use App\Models\Alerts\AlertDelivery;
use App\Models\Deployment;
use Illuminate\Support\Facades\Cache;

/**
 * Deploy news (D124, docs/15 §3.5): a deployment went live, so the channels
 * that subscribed hear "web is live in production" with the address, a
 * probation rollback, or, for a preview, "Preview of #42 is ready" once
 * every service of it is live (once per set of live deployments, so two
 * services finishing together send one message). Deliveries reuse the
 * alert pipeline (DeliverAlertJob, its retries and the channel's last
 * delivery line).
 */
final readonly class QueueDeploymentNews
{
    /**
     * @return int deliveries queued
     */
    public function handle(Deployment $deployment): int
    {
        if ($deployment->status !== DeploymentStatus::Active || $deployment->purpose !== DeploymentPurpose::Release) {
            return 0;
        }

        $deployment->loadMissing('environment');
        $event = $this->event($deployment);

        if (! $event instanceof AlertDeliveryEvent) {
            return 0;
        }

        $channels = AlertChannel::query()
            ->where('team_id', $deployment->team_id)
            ->where('enabled', true)
            ->orderBy('id')
            ->get()
            ->filter(static fn (AlertChannel $channel): bool => $channel->hears($event));

        $count = 0;

        foreach ($channels as $channel) {
            $delivery = new AlertDelivery(['deployment_id' => $deployment->id, 'channel_id' => $channel->id, 'event' => $event]);
            $delivery->save();
            dispatch(new DeliverAlertJob($delivery->id));
            $count++;
        }

        return $count;
    }

    private function event(Deployment $deployment): ?AlertDeliveryEvent
    {
        if ($deployment->environment->kind !== EnvironmentKind::Preview) {
            return is_string($deployment->rollback_reason) && $deployment->rollback_reason !== ''
                ? AlertDeliveryEvent::RolledBack
                : AlertDeliveryEvent::Live;
        }

        $current = Deployment::query()
            ->where('environment_id', $deployment->environment_id)
            ->currentPerInstance()
            ->withPurpose(DeploymentPurpose::Release)
            ->get(['id', 'status', 'service_instance_id']);

        if ($current->contains(static fn (Deployment $other): bool => $other->status !== DeploymentStatus::Active)) {
            return null;
        }

        $key = 'preview-ready:'.$deployment->environment_id.':'.hash('sha256', $current->pluck('id')->sort()->implode(','));

        return Cache::add($key, true, now()->addDay()) ? AlertDeliveryEvent::PreviewReady : null;
    }
}
