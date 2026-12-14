<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertKind;
use App\Enums\Alerts\AlertRule;
use App\Enums\Buckets\BucketStandbyStatus;
use App\Enums\ServerStatus;
use App\Models\Buckets\BucketStandby;
use App\Services\NodeStates\BucketStandbys;
use App\Support\Links;
use Carbon\CarbonImmutable;

/**
 * A Bucket service's standby copy (D160): behind for 30 minutes while the
 * bucket's server is online (from the last complete pass, or from when the
 * copy was set up while the first copy runs), or deletions held back by the
 * guard. A copy waiting for its old server after a failover doesn't alert:
 * that server's own alert covers it.
 */
final readonly class BucketCopyBehind extends AlertCondition
{
    public function rule(): AlertRule
    {
        return AlertRule::BucketCopy;
    }

    public function resolvedReason(): string
    {
        return 'The copy is in sync again.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $out = [];
        $cutoff = $now->subMinutes(BucketStandby::BEHIND_ALERT_MINUTES);

        $standbys = BucketStandby::query()
            ->where('status', '!=', BucketStandbyStatus::Rejoining->value)
            ->with(['server', 'serviceInstance.service', 'serviceInstance.environment.project'])
            ->orderBy('id')
            ->get();

        foreach ($standbys as $standby) {
            $instance = $standby->serviceInstance;
            $primary = BucketStandbys::primaryPlacement($instance)?->server;
            $copy = $standby->server;
            $name = $instance->service->name;
            $environment = $instance->environment;
            $href = Links::serviceSettings($instance, 'source', 'copy');

            if ($standby->guard_since !== null) {
                $count = number_format($standby->pending_deletes);
                $subject = "bucket_copy:{$instance->public_id}:guard";
                $out[$standby->team_id.'|'.$subject] = fn (): AlertSignal => new AlertSignal(
                    team: $this->team($standby->team_id),
                    rule: AlertRule::BucketCopy,
                    subject: $subject,
                    title: "{$count} files of {$name} were deleted, the copy on {$copy->name} keeps them",
                    summary: 'More than a tenth of the files were deleted, so launchroom stopped mirroring deletions to the copy. Confirm them in the bucket’s settings if they were deleted on purpose; otherwise restore them from a backup.',
                    href: $href,
                    project: $environment->project,
                    environment: $environment,
                    serviceInstance: $instance,
                    server: $copy,
                    kind: AlertKind::DeletionsHeld,
                );
            }

            $since = $standby->last_synced_at ?? $standby->created_at;

            if ($primary === null || $primary->status !== ServerStatus::Online || $since === null || $since->greaterThan($cutoff)) {
                continue;
            }

            $minutes = (int) floor($since->diffInMinutes($now, true));
            $subject = "bucket_copy:{$instance->public_id}:behind";
            $out[$standby->team_id.'|'.$subject] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($standby->team_id),
                rule: AlertRule::BucketCopy,
                subject: $subject,
                title: "The copy of {$name} on {$copy->name} is {$minutes} minutes behind",
                summary: ($standby->error !== null ? 'The last sync failed: '.mb_substr($standby->error, 0, 300).' ' : '')
                    .'If the bucket’s server goes offline now, files written since then would be missing on the copy.',
                href: $href,
                project: $environment->project,
                environment: $environment,
                serviceInstance: $instance,
                server: $copy,
                kind: AlertKind::CopyBehind,
            );
        }

        return $out;
    }
}
