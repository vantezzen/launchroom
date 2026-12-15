<?php

declare(strict_types=1);

namespace App\Actions\Logs;

use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskStatus;
use App\Enums\DeploymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Deletes build and deploy log chunks (not runtime, docs/15 §7) past
 * `launchroom.logs.build_retention_days`, in batches:
 *
 * - chunks of deployments that ended (failed, cancelled, superseded) before
 *   the cutoff, except the newest `build_keep_deployments` deployments of
 *   each service instance, so a service's recent history keeps its steps;
 *   a live (active) deployment keeps its log however old it is;
 * - chunks of tasks without a deployment (backups, inventory scans, …) that
 *   ended before the cutoff. One-off commands keep their output as long as
 *   their run (PruneCommandRuns).
 *
 * Idempotent; run by `launchroom:logs:prune` next to PruneRuntimeLogs.
 */
final readonly class PruneBuildLogs
{
    private const int BATCH = 5000;

    /**
     * @return int deleted chunks
     */
    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $now->subDays(config()->integer('launchroom.logs.build_retention_days'));
        $keep = config()->integer('launchroom.logs.build_keep_deployments');

        $ended = array_map(static fn (DeploymentStatus $status): string => $status->value, DeploymentStatus::terminal());
        $placeholders = implode(', ', array_fill(0, count($ended), '?'));

        $deleted = $this->deleteWhere(<<<SQL
            NOT runtime AND deployment_id IN (
              SELECT id FROM (
                SELECT id, status, finished_at, row_number() OVER (PARTITION BY service_instance_id ORDER BY id DESC) AS rank
                FROM deployments
              ) d WHERE d.rank > ? AND d.status IN ({$placeholders}) AND d.finished_at < ?
            )
            SQL, [$keep, ...$ended, $cutoff]);

        $taskEnded = array_map(static fn (DaemonTaskStatus $status): string => $status->value, DaemonTaskStatus::terminal());
        $taskPlaceholders = implode(', ', array_fill(0, count($taskEnded), '?'));

        $deleted += $this->deleteWhere(<<<SQL
            NOT runtime AND deployment_id IS NULL AND daemon_task_id IN (
              SELECT id FROM daemon_tasks
              WHERE status IN ({$taskPlaceholders}) AND finished_at < ? AND (purpose IS NULL OR purpose <> ?)
            )
            SQL, [...$taskEnded, $cutoff, DaemonTaskPurpose::CommandRun->value]);

        return $deleted;
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function deleteWhere(string $where, array $bindings): int
    {
        $total = 0;

        do {
            $n = DB::delete("DELETE FROM log_chunks WHERE id IN (SELECT id FROM log_chunks WHERE {$where} LIMIT ".self::BATCH.')', $bindings);
            $total += $n;
        } while ($n === self::BATCH);

        return $total;
    }
}
