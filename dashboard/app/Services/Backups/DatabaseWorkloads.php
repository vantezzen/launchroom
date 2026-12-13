<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Data\Services\DatabaseSource;
use App\Enums\DaemonFeature;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;

/**
 * Where a database service instance runs right now: the serving, healthy
 * placement of its active deployment. Backup and restore tasks go to that
 * server (docs/14 §2: the dump runs inside the database container).
 */
final class DatabaseWorkloads
{
    /**
     * Why $server's launchroomd can't run backup, restore or verification
     * tasks of this engine (it predates the engine, D47), or null.
     */
    public static function unsupportedBy(DatabaseSource $source, Server $server, string $doing = 'back up'): ?string
    {
        $feature = $source->engine->daemonFeature();

        return ! $feature instanceof DaemonFeature || $server->supportsDaemonFeature($feature)
            ? null
            : "Update {$server->name} in Settings → Updates to {$doing} {$source->engine->label()}.";
    }

    /** What the instance runs, at its own major version (D148). */
    public static function source(ServiceInstance $instance): ?DatabaseSource
    {
        return $instance->databaseSource();
    }

    /**
     * The serving placement of one of $instance's deployments that runs
     * (the old version of an upgrade while the new one starts, D148).
     */
    public static function servingOf(ServiceInstance $instance, ?int $deploymentId): ?Placement
    {
        if ($deploymentId === null) {
            return null;
        }

        return Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('deployment_id', $deploymentId)
            ->where('role', WorkloadRole::Serving->value)
            ->whereIn('phase', WorkloadPhase::serving())
            ->with('server')
            ->orderBy('slot')
            ->first();
    }

    public static function servingPlacement(ServiceInstance $instance): ?Placement
    {
        if ($instance->active_deployment_id === null) {
            return null;
        }

        return Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('deployment_id', $instance->active_deployment_id)
            ->where('role', WorkloadRole::Serving->value)
            // A hibernating database (previews, docs/24 §10) wakes for the task that needs it.
            ->whereIn('phase', [...WorkloadPhase::serving(), WorkloadPhase::Hibernating])
            ->with('server')
            ->orderBy('slot')
            ->first();
    }
}
