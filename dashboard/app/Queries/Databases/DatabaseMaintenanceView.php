<?php

declare(strict_types=1);

namespace App\Queries\Databases;

use App\Data\Databases\DatabaseMaintenanceData;
use App\Data\Databases\DatabaseMaintenanceRunData;
use App\Data\Databases\DatabaseTableData;
use App\Data\Protocol\V1\DbMaintenanceResult;
use App\Data\Protocol\V1\DbTableStat;
use App\Data\Protocol\V1\Tasks\DbMaintenanceSpec;
use App\Data\Protocol\V1\Tasks\TableRef;
use App\Data\Services\DatabaseSource;
use App\Enums\DaemonTaskStatus;
use App\Enums\Databases\MaintenanceAction;
use App\Enums\Databases\MaintenanceRefusal;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseMaintenance;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * The Maintenance settings page of a managed database (D169): the newest
 * measured sizes, and the newest cleanup while it runs and for a day after.
 * Null for services without maintenance.
 */
final readonly class DatabaseMaintenanceView
{
    /** Newest tasks looked at: one measurement or cleanup with sizes is among them. */
    private const int LOOKBACK = 20;

    public function for(ServiceInstance $instance): ?DatabaseMaintenanceData
    {
        $source = DatabaseMaintenance::source($instance);

        if (! $source instanceof DatabaseSource) {
            return null;
        }

        $placement = DatabaseWorkloads::servingPlacement($instance);
        /** @var Collection<int, DaemonTask> $tasks */
        $tasks = $placement instanceof Placement ? DatabaseMaintenance::tasks($placement)->latest('id')->limit(self::LOOKBACK)->get() : new Collection;
        $measured = $tasks->first(static fn (DaemonTask $task): bool => $task->result?->dbMaintenance instanceof DbMaintenanceResult)?->result?->dbMaintenance;
        $newestInspect = $tasks->first(static fn (DaemonTask $task): bool => self::spec($task)?->action === MaintenanceAction::Inspect);
        $newestRun = $tasks->first(static fn (DaemonTask $task): bool => ! in_array(self::spec($task)?->action, [null, MaintenanceAction::Inspect], true));
        $shown = $newestRun instanceof DaemonTask && (! $newestRun->status->isTerminal() || $newestRun->finished_at?->gt(now()->subDay()) === true) ? $newestRun : null;
        $newest = $tasks->first();

        return new DatabaseMaintenanceData(
            engineLabel: $source->engine->label(),
            serverName: $placement instanceof Placement ? $placement->server->name : '',
            unavailable: DatabaseMaintenance::unavailable($instance, $source, $placement),
            awake: DatabaseMaintenance::awake($placement),
            measuring: $newestInspect instanceof DaemonTask && ! $newestInspect->status->isTerminal(),
            measureError: $newestInspect instanceof DaemonTask && $newestInspect->is($newest) && $newestInspect->status === DaemonTaskStatus::Failed
                ? $this->failure($newestInspect)
                : null,
            measuredAt: $measured?->measuredAt,
            databaseBytes: $measured?->databaseBytes,
            freeBytes: $measured?->freeBytes,
            diskBytes: $measured?->diskBytes,
            tableCount: $measured->tableCount ?? 0,
            tables: array_map(static fn (DbTableStat $table): DatabaseTableData => new DatabaseTableData(
                schema: $table->schema,
                name: $table->name,
                totalBytes: $table->totalBytes,
                indexBytes: $table->indexBytes,
                liveRows: $table->liveRows,
                deadRows: $table->deadRows,
                reclaimableBytes: $table->reclaimableBytes,
                fullNeedsBytes: $table->fullNeedsBytes,
                fits: $measured?->freeBytes === null ? null : $table->fullNeedsBytes <= $measured->freeBytes,
                vacuumedAt: $table->vacuumedAt,
            ), $measured->tables ?? []),
            run: $shown instanceof DaemonTask ? $this->run($shown) : null,
        );
    }

    private function run(DaemonTask $task): ?DatabaseMaintenanceRunData
    {
        $spec = self::spec($task);

        if (! $spec instanceof DbMaintenanceSpec) {
            return null;
        }

        $result = $task->result?->dbMaintenance;

        return new DatabaseMaintenanceRunData(
            id: $task->public_id,
            status: $task->status,
            action: $spec->action,
            table: $spec->table instanceof TableRef ? ($spec->table->schema ?? 'public').'.'.$spec->table->name : null,
            startedAt: ($task->leased_at ?? $task->created_at)?->toImmutable(),
            finishedAt: $task->finished_at?->toImmutable(),
            cancelling: $task->cancel_requested_at !== null && ! $task->status->isTerminal(),
            beforeBytes: $result?->beforeBytes,
            afterBytes: $result?->afterBytes,
            message: $task->status === DaemonTaskStatus::Failed ? $this->failure($task) : null,
        );
    }

    private function failure(DaemonTask $task): string
    {
        $result = $task->result?->dbMaintenance;

        return match ($result?->refusal) {
            MaintenanceRefusal::NoSpace => sprintf(
                'Not started: the new copy needs up to %s free and the server has %s. Free some space first, or choose a smaller table. The table is unchanged.',
                Number::fileSize($result->neededBytes ?? 0, 1), Number::fileSize($result->freeBytes ?? 0, 1),
            ),
            MaintenanceRefusal::SpaceRanOut => 'Stopped because free space on the server ran low. The table is unchanged and the unfinished copy was removed.',
            MaintenanceRefusal::FreeUnknown => 'Not started: the free space on the server couldn’t be read. The table is unchanged.',
            MaintenanceRefusal::TableMissing => 'This table doesn’t exist any more.',
            MaintenanceRefusal::Locked => 'Not started: other queries kept the table in use for 10 seconds. Try again when the app is less busy.',
            MaintenanceRefusal::Busy => 'Another cleanup was already running on this database.',
            null => $task->error === null ? 'It didn’t finish.' : mb_ucfirst(mb_substr($task->error, 0, 300)),
        };
    }

    private static function spec(DaemonTask $task): ?DbMaintenanceSpec
    {
        $spec = $task->taskSpec();

        return $spec instanceof DbMaintenanceSpec ? $spec : null;
    }
}
