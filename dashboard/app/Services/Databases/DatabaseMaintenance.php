<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Services\DatabaseSource;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\WorkloadPhase;
use App\Models\DaemonTask;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Services\Backups\DatabaseWorkloads;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which databases have maintenance, where it runs and its tasks (D169).
 * Tasks are found by the workload in their spec: a new container starts
 * with fresh measurements.
 */
final class DatabaseMaintenance
{
    /** Engines launchroomd has maintenance for (`dbMaintenanceEngines` in Go). */
    public const array ENGINES = [DatabaseEngine::Postgres];

    public static function source(ServiceInstance $instance): ?DatabaseSource
    {
        $source = $instance->removed_at === null ? DatabaseWorkloads::source($instance) : null;

        return $source instanceof DatabaseSource && in_array($source->engine, self::ENGINES, true) ? $source : null;
    }

    /** Why maintenance can't run on $placement now, or null. */
    public static function unavailable(ServiceInstance $instance, DatabaseSource $source, ?Placement $placement): ?string
    {
        return match (true) {
            ! $placement instanceof Placement => "{$source->engine->label()} isn’t running right now. Deploy it first.",
            ! $placement->server->status->isReachable() => "{$placement->server->name} is offline.",
            ! $placement->server->supportsDaemonFeature(DaemonFeature::DbMaintenance) => "Update {$placement->server->name} in Settings → Updates to clean up databases on it.",
            DatabaseUpgradeRun::workingOn($instance->id) => 'A version upgrade of this database is running. Wait for it to finish.',
            DatabasePasswordRun::openFor($instance->id) instanceof DatabasePasswordRun => 'The password of this database is being changed. Wait for it to finish.',
            StorageMove::openFor($instance->id) instanceof StorageMove => 'The data of this database is moving to another storage. Wait for it to finish.',
            default => null,
        };
    }

    public static function awake(?Placement $placement): bool
    {
        return $placement instanceof Placement && $placement->phase !== WorkloadPhase::Hibernating;
    }

    /**
     * @return Builder<DaemonTask>
     */
    public static function tasks(Placement $placement): Builder
    {
        return DaemonTask::query()
            ->where('server_id', $placement->server_id)
            ->where('type', DaemonTaskType::DbMaintenance->value)
            ->where('spec->workload', $placement->workload_id);
    }
}
