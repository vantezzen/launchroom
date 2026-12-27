<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\HoldKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Services\Holds\Holds;
use App\Services\Holds\UpgradeHolds;
use Illuminate\Support\Facades\DB;

/**
 * Calls an upgrade off before its copy starts (D148): the new version
 * stops and its volume goes, the apps start again, the database was never
 * changed. Once the copy runs it finishes or fails on its own.
 */
final readonly class CancelDatabaseUpgrade
{
    public function __construct(
        private AbandonUpgradeTarget $abandon,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DatabaseUpgradeRun $run, AuditActor $actor): DatabaseUpgradeRun
    {
        return DB::transaction(function () use ($run, $actor): DatabaseUpgradeRun {
            $run = DatabaseUpgradeRun::query()->whereKey($run->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();

            if (! $run->status->cancellable()) {
                throw DomainRuleViolation::conflict('The data is already being copied, so the upgrade can’t be cancelled any more.');
            }

            $held = $run->status->holds() ? UpgradeHolds::heldBy($run) : [];
            $this->abandon->handle($run);
            $run->transitionTo(DatabaseUpgradeStatus::Cancelled);

            if ($held !== []) {
                Holds::changed(HoldKind::Upgrade, $held);
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabaseUpgradeCancelled,
                actor: $actor,
                teamId: $run->team_id,
                subjectType: 'service',
                subjectId: $run->serviceInstance->service->public_id,
                meta: ['upgrade' => $run->public_id],
            ));

            return $run;
        });
    }
}
