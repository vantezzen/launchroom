<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Databases\StartDatabaseMaintenanceInput;
use App\Data\Protocol\V1\Tasks\DbMaintenanceSpec;
use App\Data\Protocol\V1\Tasks\TableRef;
use App\Data\Services\DatabaseSource;
use App\Enums\AuditAction;
use App\Enums\Databases\MaintenanceAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseMaintenance;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Measures a managed database's tables, cleans it up (VACUUM) or rewrites
 * one table to give its space back to the disk (VACUUM FULL), as a
 * `db_maintenance` task pinned to the database's server (D169). One at a
 * time per database; measuring while a measurement runs returns that one.
 * The free space for a rewrite is checked on the server right before it
 * starts, never from numbers this page showed.
 */
final readonly class StartDatabaseMaintenance
{
    public function __construct(
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, StartDatabaseMaintenanceInput $input, User $user, AuditActor $actor): DaemonTask
    {
        return DB::transaction(function () use ($instance, $input, $user, $actor): DaemonTask {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment'])->lockForUpdate()->firstOrFail();
            $source = DatabaseMaintenance::source($instance);
            $placement = DatabaseWorkloads::servingPlacement($instance);

            if (! $source instanceof DatabaseSource) {
                throw DomainRuleViolation::conflict('This service has no database maintenance.');
            }

            $unavailable = DatabaseMaintenance::unavailable($instance, $source, $placement);

            if ($unavailable !== null || ! $placement instanceof Placement) {
                throw DomainRuleViolation::conflict($unavailable ?? 'The database isn’t running.');
            }

            $open = DatabaseMaintenance::tasks($placement)->open()->latest('id')->first();

            if ($open instanceof DaemonTask) {
                $spec = $open->taskSpec();

                if ($input->action === MaintenanceAction::Inspect && $spec instanceof DbMaintenanceSpec && $spec->action === MaintenanceAction::Inspect) {
                    return $open;
                }

                throw DomainRuleViolation::conflict($spec instanceof DbMaintenanceSpec && $spec->action === MaintenanceAction::Inspect
                    ? 'The table sizes are being read. Try again in a moment.'
                    : 'A cleanup is already running on this database.');
            }

            $table = $input->table === null ? null : new TableRef($input->table, $input->schema);
            $task = $this->tasks->create(
                $instance->team_id,
                new DbMaintenanceSpec($placement->workload_id, $source->engine->value, $input->action, $table),
                $input->action->timeoutSeconds(),
                pin: $placement->server,
                requestedById: $user->id,
            );

            if ($input->action !== MaintenanceAction::Inspect) {
                $this->audit->handle(new AuditEntryData(
                    action: AuditAction::DatabaseMaintenanceStarted,
                    actor: $actor,
                    teamId: $instance->team_id,
                    subjectType: 'service',
                    subjectId: $instance->service->public_id,
                    meta: [
                        'task' => $task->public_id,
                        'environment' => $instance->environment->public_id,
                        'maintenance' => $input->action->value,
                        'table' => $table instanceof TableRef ? "{$table->schema}.{$table->name}" : null,
                    ],
                ));
            }

            return $task;
        });
    }
}
