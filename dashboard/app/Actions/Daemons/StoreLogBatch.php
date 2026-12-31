<?php

declare(strict_types=1);

namespace App\Actions\Daemons;

use App\Data\Protocol\V1\LogBatch;
use App\Data\Protocol\V1\LogChunk as LogChunkData;
use App\Data\Protocol\V1\LogLine;
use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\LogSourceKind;
use App\Events\LogChunksStored;
use App\Exceptions\DomainRuleViolation;
use App\Models\Commands\CommandRun;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\LogChunk;
use App\Models\Placement;
use App\Models\Server;
use App\Services\Deployments\DeploymentLogMasker;
use App\Services\Deployments\RetiredWorkloads;
use App\Services\Logs\StoredLogLines;
use App\Support\Deployments\LogSections;
use App\Support\Logs\LogChunkRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Stores shipped log chunks (docs/03 §9). Re-sent chunks (same source and
 * seq) are ignored. A server only writes logs about what it runs (docs/09
 * §2, review L1):
 *
 * - `task`: a task this server holds, else the batch is refused (403);
 * - `deployment`: a deployment of its team with a task or placement on this
 *   server;
 * - `workload`: a placement on this server.
 *
 * Deployment and workload chunks that don't belong to this server are
 * dropped and logged (a stale workload must not block the batch). Lines that
 * belong to a deployment are masked against its secret values before they
 * are stored (DeploymentLogMasker, review M2).
 *
 * Container output that is stored already is left out (StoredLogLines): a
 * live tail next to continuous shipping, a second viewer's tail, a batch
 * sent again under another seq.
 *
 * Every chunk is stored with its scope for search (project, environment and
 * service of its deployment), whether it is runtime output (workload chunks
 * and live tails), its counts and each line's guessed level (docs/08 §12).
 *
 * Build and deploy output is not pruned like runtime lines (PruneBuildLogs
 * keeps it for months), so its ingestion is bounded (docs/15 §7): chunks of
 * a task, or of a deployment that failed, was cancelled or superseded, more
 * than `launchroom.logs.late_minutes` after it ended are dropped, and so are
 * non-runtime chunks beyond `max_source_mb` per deployment (per task for a
 * task without one). A server's own sequence numbers can't get around it.
 */
final readonly class StoreLogBatch
{
    /** launchroomd's step of a starting container's first output (logship.StartupStep, D68). */
    private const string STARTUP_STEP = 'startup';

    public function __construct(
        private DeploymentLogMasker $masker,
        private StoredLogLines $storedLines,
    ) {}

    public function handle(Server $server, LogBatch $batch): void
    {
        $stored = DB::transaction(fn (): array => $this->store($server, $batch));

        if ($stored !== []) {
            event(new LogChunksStored($server->team_id, $server->id, array_map(
                static fn (LogChunkData $chunk): array => ['kind' => $chunk->source->kind, 'id' => $chunk->source->id],
                $stored,
            )));
        }
    }

    /**
     * @return list<LogChunkData> the chunks that were stored
     */
    private function store(Server $server, LogBatch $batch): array
    {
        [$placed, $scopes] = $this->placed($server, $batch);
        /** @var array<string, bool> $late */
        $late = [];
        /** @var list<array{chunk: LogChunkData, lines: list<array<string, mixed>>, scope: LogChunkRow|null, taskId: int|null, deploymentId: int|null, runtime: bool}> $entries */
        $entries = [];
        /** @var array<int, array{LogChunkRow, list<array<string, mixed>>}> $output container output by its entry */
        $output = [];
        $this->masker->load(array_values($placed));

        foreach ($batch->chunks as $chunk) {
            /** @var LogChunkData $chunk */
            [$taskId, $deploymentId, $tail, $maskWith] = $this->owner($server, $chunk, $placed);
            $maskWith ??= $deploymentId;

            if ($taskId === null && $deploymentId === null && $chunk->source->kind !== LogSourceKind::Task) {
                Log::warning('Dropped log chunk for a source this server does not run.', [
                    'server' => $server->public_id,
                    'kind' => $chunk->source->kind->value,
                    'source' => $chunk->source->id,
                ]);

                continue;
            }

            // A starting container's first output (D68, step `startup`) is
            // part of its deployment's log: it goes to the step the
            // deployment is in and is kept like build output (not runtime).
            $startup = $chunk->source->kind === LogSourceKind::Workload && $deploymentId !== null
                && array_all($chunk->lines, static fn (LogLine $line): bool => $line->step === self::STARTUP_STEP);
            $section = $startup ? $this->section($deploymentId) : null;

            $lines = array_map(function (LogLine $line) use ($maskWith, $section): array {
                /** @var array<string, mixed> $data */
                $data = $line->toArray();
                $data['text'] = $maskWith !== null ? $this->masker->mask($maskWith, $line->text) : $line->text;

                if ($section !== null) {
                    $data['step'] = $section;
                }

                return $data;
            }, $chunk->lines);

            $sourceKey = $chunk->source->kind->value.':'.$chunk->source->id;

            if ($late[$sourceKey] ??= $this->endedLongAgo($chunk, $taskId, $deploymentId)) {
                Log::warning('Dropped log chunk shipped long after its task or deployment ended.', [
                    'server' => $server->public_id,
                    'kind' => $chunk->source->kind->value,
                    'source' => $chunk->source->id,
                ]);

                continue;
            }

            $scope = $deploymentId === null ? null : ($scopes[$deploymentId] ??= $this->scope($deploymentId));

            if ($scope instanceof LogChunkRow && ($tail || $chunk->source->kind === LogSourceKind::Workload)) {
                $output[count($entries)] = [$scope, $lines];
            }

            $runtime = $tail || ($chunk->source->kind === LogSourceKind::Workload && $section === null);
            $entries[] = ['chunk' => $chunk, 'lines' => $lines, 'scope' => $scope, 'taskId' => $taskId, 'deploymentId' => $deploymentId, 'runtime' => $runtime];
        }

        $this->storedLines->hold($server->id, array_map(static fn (array $of): int => $of[0]->deploymentId, array_values($output)));
        $known = $this->storedLines->known($server->id, $output);
        $rows = [];
        $stored = [];
        /** @var array<string, int> $budgets bytes left per source of non-runtime lines */
        $budgets = [];

        foreach ($entries as $entry => ['chunk' => $chunk, 'lines' => $lines, 'scope' => $scope, 'taskId' => $taskId, 'deploymentId' => $deploymentId, 'runtime' => $runtime]) {
            if (isset($known[$entry])) {
                $lines = array_values(array_filter($lines, static fn (int $index): bool => ! $known[$entry][$index], ARRAY_FILTER_USE_KEY));

                if ($lines === []) {
                    continue;
                }
            }

            $row = LogChunkRow::build(
                $server->team_id,
                $server->id,
                $chunk->source->kind,
                $chunk->source->id,
                $chunk->seq,
                $lines,
                $runtime,
                $scope,
                $taskId,
            );

            if (! $runtime) {
                $budgetKey = $deploymentId !== null ? "d:{$deploymentId}" : "t:{$taskId}";
                $budgets[$budgetKey] ??= $this->budget($deploymentId, $taskId);
                $bytes = is_int($row['bytes']) ? $row['bytes'] : 0;

                if ($bytes > $budgets[$budgetKey]) {
                    Log::warning('Dropped log chunk beyond the stored log limit of its deployment or task.', [
                        'server' => $server->public_id,
                        'kind' => $chunk->source->kind->value,
                        'source' => $chunk->source->id,
                    ]);
                    $budgets[$budgetKey] = 0;

                    continue;
                }

                $budgets[$budgetKey] -= $bytes;
            }

            $rows[] = $row;
            $stored[] = $chunk;
        }

        if ($rows !== []) {
            LogChunk::query()->insertOrIgnore($rows);
        }

        return $stored;
    }

    /**
     * The task and deployment a chunk belongs to on this server, whether it
     * is a live tail, and the deployment whose secrets to mask when it isn't
     * the one it belongs to (a one-off command, D105, belongs to none);
     * [null, null, false, null] when a deployment/workload source isn't this
     * server's.
     *
     * @param  array<string, int>  $placed  deployment ids of the workloads on this server
     * @return array{int|null, int|null, bool, int|null}
     *
     * @throws DomainRuleViolation for tasks this server doesn't hold
     */
    private function owner(Server $server, LogChunkData $chunk, array $placed): array
    {
        return match ($chunk->source->kind) {
            LogSourceKind::Task => $this->taskOwner($server, $chunk->source->id),
            LogSourceKind::Deployment => [null, $this->deploymentOnServer($server, $chunk->source->id), false, null],
            LogSourceKind::Workload => [null, $placed[$chunk->source->id] ?? null, false, null],
        };
    }

    /**
     * @return array{int, int|null, bool, int|null}
     *
     * @throws DomainRuleViolation
     */
    private function taskOwner(Server $server, string $publicId): array
    {
        $task = DaemonTask::query()
            ->where('public_id', $publicId)
            ->where('server_id', $server->id)
            ->first(['id', 'type', 'deployment_id', 'purpose']);

        if (! $task instanceof DaemonTask) {
            throw DomainRuleViolation::forbidden('Logs can only be shipped for tasks this server holds.');
        }

        $command = $task->purpose === DaemonTaskPurpose::CommandRun
            ? CommandRun::query()->where('daemon_task_id', $task->id)->value('deployment_id')
            : null;

        return [$task->id, $task->deployment_id, $task->type === DaemonTaskType::Logs, is_int($command) ? $command : null];
    }

    /**
     * Whether the chunk's task, or its deployment (when it failed, was
     * cancelled or superseded), ended more than `late_minutes` ago. A live
     * deployment's later lines (startup output of a new replica) still count.
     */
    private function endedLongAgo(LogChunkData $chunk, ?int $taskId, ?int $deploymentId): bool
    {
        $before = now()->subMinutes(config()->integer('launchroom.logs.late_minutes'));

        return match ($chunk->source->kind) {
            LogSourceKind::Task => $taskId !== null && DaemonTask::query()->whereKey($taskId)->where('finished_at', '<', $before)->exists(),
            LogSourceKind::Deployment => $deploymentId !== null && Deployment::query()->whereKey($deploymentId)
                ->whereIn('status', array_map(static fn (DeploymentStatus $status): string => $status->value, DeploymentStatus::terminal()))
                ->where('finished_at', '<', $before)
                ->exists(),
            LogSourceKind::Workload => false,
        };
    }

    /**
     * Bytes of build/deploy lines a deployment (or a task without one) may
     * still store.
     */
    private function budget(?int $deploymentId, ?int $taskId): int
    {
        $query = LogChunk::query()->where('runtime', false);
        $query = $deploymentId !== null
            ? $query->where('deployment_id', $deploymentId)
            : $query->whereNull('deployment_id')->where('daemon_task_id', $taskId);

        return max(0, config()->integer('launchroom.logs.max_source_mb') * 1024 * 1024 - (int) $query->sum('bytes'));
    }

    /**
     * Project, environment and service of a deployment (search scope).
     */
    private function scope(int $deploymentId): LogChunkRow
    {
        $row = $this->scopes()->where('deployments.id', $deploymentId)->first();

        return $row === null ? new LogChunkRow($deploymentId, 0, 0, 0) : $this->scopeFrom($row);
    }

    private function scopes(): Builder
    {
        return DB::table('deployments')
            ->join('service_instances', 'service_instances.id', '=', 'deployments.service_instance_id')
            ->join('services', 'services.id', '=', 'service_instances.service_id')
            ->select(['deployments.id', 'services.project_id', 'deployments.environment_id', 'services.id as service_id']);
    }

    private function scopeFrom(stdClass $row): LogChunkRow
    {
        $id = static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;

        return new LogChunkRow($id($row->id), $id($row->project_id), $id($row->environment_id), $id($row->service_id));
    }

    private function deploymentOnServer(Server $server, string $publicId): ?int
    {
        $deploymentId = Deployment::query()
            ->where('team_id', $server->team_id)
            ->where('public_id', $publicId)
            ->value('id');

        if (! is_int($deploymentId)) {
            return null;
        }

        $runsHere = DaemonTask::query()->where('server_id', $server->id)->where('deployment_id', $deploymentId)->exists()
            || Placement::query()->where('server_id', $server->id)->where('deployment_id', $deploymentId)->exists();

        return $runsHere ? $deploymentId : null;
    }

    /**
     * The deployments of the batch's workloads, and their search scopes.
     *
     * @return array{array<string, int>, array<int, LogChunkRow>}
     */
    private function placed(Server $server, LogBatch $batch): array
    {
        $workloads = [];

        foreach ($batch->chunks as $chunk) {
            /** @var LogChunkData $chunk */
            if ($chunk->source->kind === LogSourceKind::Workload) {
                $workloads[$chunk->source->id] = true;
            }
        }

        if ($workloads === []) {
            return [[], []];
        }

        $placed = [];
        $scopes = [];
        $rows = $this->scopes()
            ->join('placements', 'placements.deployment_id', '=', 'deployments.id')
            ->where('placements.server_id', $server->id)
            ->whereIn('placements.workload_id', array_keys($workloads))
            ->addSelect('placements.workload_id')
            ->get();

        foreach ($rows as $row) {
            $scope = $this->scopeFrom($row);
            $scopes[$scope->deploymentId] = $scope;

            if (is_string($row->workload_id)) {
                $placed[$row->workload_id] = $scope->deploymentId;
            }
        }

        foreach (array_keys($workloads) as $workloadId) {
            // A failed rollout's container prints its last lines after its
            // placement was removed (D68).
            $retired = isset($placed[$workloadId]) ? null : RetiredWorkloads::deploymentOf($server->id, $workloadId);

            if ($retired !== null) {
                $placed[$workloadId] = $retired;
            }
        }

        return [$placed, $scopes];
    }

    /**
     * The deployment step startup output belongs to (LogSections).
     */
    private function section(int $deploymentId): string
    {
        $deployment = Deployment::query()->whereKey($deploymentId)->first();

        return $deployment instanceof Deployment ? LogSections::current($deployment) : 'runtime';
    }
}
