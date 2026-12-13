<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\VolumeRetirementStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\VolumeRetirement;
use Illuminate\Support\Facades\DB;

/**
 * "Keep PostgreSQL 17" (D148): the window ends now, the old volume is
 * deleted with the next volume sweep (its retirement is due), and the
 * database can be upgraded again.
 */
final readonly class KeepDatabaseUpgrade
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DatabaseUpgradeRun $run, AuditActor $actor): DatabaseUpgradeRun
    {
        return DB::transaction(function () use ($run, $actor): DatabaseUpgradeRun {
            $run = DatabaseUpgradeRun::query()->whereKey($run->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();

            if ($run->status !== DatabaseUpgradeStatus::Succeeded) {
                throw DomainRuleViolation::conflict('This upgrade isn’t waiting for a decision.');
            }

            VolumeRetirement::query()
                ->where('volume_public_id', $run->old_volume_public_id)
                ->where('status', VolumeRetirementStatus::Retained->value)
                ->update(['retain_until' => now()]);

            $run->forceFill(['retain_until' => now()]);
            $run->transitionTo(DatabaseUpgradeStatus::Completed);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabaseUpgradeKept,
                actor: $actor,
                teamId: $run->team_id,
                subjectType: 'service',
                subjectId: $run->serviceInstance->service->public_id,
                meta: ['upgrade' => $run->public_id, 'version' => $run->to_version],
            ));

            return $run;
        });
    }
}
