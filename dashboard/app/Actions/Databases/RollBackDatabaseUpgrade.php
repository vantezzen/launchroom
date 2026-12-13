<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\HoldKind;
use App\Enums\VolumeRetirementStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Databases\AdvanceDatabaseUpgradesJob;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\VolumeRetirement;
use App\Services\Holds\Holds;
use App\Services\Holds\UpgradeHolds;
use Illuminate\Support\Facades\DB;

/**
 * "Roll back to PostgreSQL 16" within the window (D148, docs/14 §15.4):
 * the apps stop, the old version runs again on its kept volume, the apps
 * start. What was written after the switch stays only on the new volume
 * (kept like any removed volume). The typed confirmation is the slug.
 */
final readonly class RollBackDatabaseUpgrade
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DatabaseUpgradeRun $run, string $confirmation, AuditActor $actor): DatabaseUpgradeRun
    {
        $run = DB::transaction(function () use ($run, $confirmation, $actor): DatabaseUpgradeRun {
            $run = DatabaseUpgradeRun::query()->whereKey($run->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();
            $slug = $run->serviceInstance->service->slug;

            if ($run->status !== DatabaseUpgradeStatus::Succeeded || $run->retain_until?->isFuture() !== true) {
                throw DomainRuleViolation::conflict('This upgrade can’t be rolled back any more.');
            }

            if (! VolumeRetirement::query()->where('volume_public_id', $run->old_volume_public_id)->where('status', VolumeRetirementStatus::Retained->value)->exists()) {
                throw DomainRuleViolation::conflict('The old version’s data is gone, so there is nothing to roll back to.');
            }

            if (! hash_equals($slug, trim($confirmation))) {
                throw DomainRuleViolation::on('confirmation', "Type {$slug} to confirm.");
            }

            $run->forceFill(['holding_since' => now(), 'error' => null]);
            $run->transitionTo(DatabaseUpgradeStatus::RollingBack);
            Holds::changed(HoldKind::Upgrade, UpgradeHolds::heldBy($run));

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabaseUpgradeRolledBack,
                actor: $actor,
                teamId: $run->team_id,
                subjectType: 'service',
                subjectId: $run->serviceInstance->service->public_id,
                meta: ['upgrade' => $run->public_id, 'outcome' => 'started', 'to' => $run->from_version],
            ));

            return $run;
        });

        dispatch(new AdvanceDatabaseUpgradesJob);

        return $run;
    }
}
