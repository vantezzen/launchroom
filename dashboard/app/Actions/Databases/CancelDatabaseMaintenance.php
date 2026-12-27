<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseMaintenance;
use App\Services\Tasks\TaskCancellation;
use Illuminate\Support\Facades\DB;

/**
 * Stops a database's running cleanup (D169). launchroomd ends the
 * statement in the database; a table half-way through its rewrite stays as
 * it was.
 */
final readonly class CancelDatabaseMaintenance
{
    public function __construct(
        private TaskCancellation $cancellation,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): void
    {
        DB::transaction(function () use ($instance, $actor): void {
            $placement = DatabaseWorkloads::servingPlacement($instance);
            $task = $placement instanceof Placement ? DatabaseMaintenance::tasks($placement)->open()->latest('id')->first() : null;

            if (! $task instanceof DaemonTask) {
                throw DomainRuleViolation::conflict('No cleanup is running on this database.');
            }

            $this->cancellation->cancel($task);
            $instance->loadMissing('service');
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabaseMaintenanceCancelled,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: ['task' => $task->public_id],
            ));
        });
    }
}
