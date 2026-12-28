<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Servers\ReplacedServiceData;
use App\Enums\AuditAction;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ServerReplacementStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\RestoreRun;
use App\Models\Server;
use App\Models\ServerReplacement;
use App\Services\Servers\ReplacementRestores;
use Illuminate\Support\Facades\DB;

/**
 * Someone doesn't want to wait for archived changes that couldn't be
 * restored so far (D176, docs/14 §9.14): the backup takes their place.
 */
final readonly class RestoreReplacementBackup
{
    public function __construct(
        private ReplacementRestores $restores,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  string  $instance  public id of a service of the replacement
     */
    public function handle(Server $old, string $instance, AuditActor $actor): void
    {
        DB::transaction(function () use ($old, $instance, $actor): void {
            $replacement = ServerReplacement::query()->where('old_server_id', $old->id)->where('status', ServerReplacementStatus::Running->value)->lockForUpdate()->latest('id')->first();
            $services = array_values($replacement?->services->items() ?? []);
            $index = array_find_key($services, static fn (ReplacedServiceData $service): bool => $service->instance === $instance);
            $service = $index === null ? null : $services[$index];
            $run = $service === null ? null : RestoreRun::query()->whereIn('public_id', $service->restoreRuns)->where('server_replacement_id', $replacement?->id)->lockForUpdate()->first();

            if (! $replacement instanceof ServerReplacement || $service === null || ! $run instanceof RestoreRun || ! $service->canUseBackup($run)) {
                throw DomainRuleViolation::conflict('The archived changes are being restored right now, or there is nothing left to decide.');
            }

            $run->forceFill(['retry_at' => null]);
            $run->transitionTo(RestoreRunStatus::Failed, 'The backup was restored instead.');
            $changed = $this->restores->fallBack($replacement, $service, $run, 'The backup was restored instead of the archived changes.');

            if (! $changed instanceof ReplacedServiceData) {
                throw DomainRuleViolation::conflict('The backup can’t be restored any more.');
            }

            $services[$index] = $changed;
            $replacement->forceFill(['services' => $services])->save();
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::RestoreStarted,
                actor: $actor,
                teamId: $replacement->team_id,
                subjectType: 'service',
                subjectId: $service->service,
                meta: ['restore' => $changed->restoreRuns[0], 'mode' => $run->mode->value, 'snapshot' => $changed->restore['snapshot'] ?? null, 'replacement' => $replacement->public_id],
            ));
        });
    }
}
