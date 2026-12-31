<?php

declare(strict_types=1);

namespace App\Services\Logs;

use App\Enums\LogSourceKind;
use App\Support\Logs\LogChunkRow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which lines of a container are stored already (D178). The same output can
 * reach the dashboard more than once: continuous shipping, the startup
 * output, a live tail per viewer (each starts with the last lines) and the
 * last lines of an exit all read the same container, and older launchroomd
 * versions send a batch again under a new seq. A line is the same when its
 * Docker time (nanoseconds), stream and text are; launchroom's own lines
 * (stream `system`) are never compared.
 *
 * Call `hold` in the transaction that stores the lines, so two copies that
 * arrive together don't miss each other.
 */
final class StoredLogLines
{
    /** A server's clock may run ahead of the time a chunk is stored. */
    private const int CLOCK_SLACK_SECONDS = 300;

    /**
     * Always in the same order: a batch covers many deployments, and two
     * batches must not wait for each other.
     *
     * @param  list<int>  $deploymentIds
     */
    public function hold(int $serverId, array $deploymentIds): void
    {
        $ids = array_values(array_unique($deploymentIds));
        sort($ids);

        if ($ids !== []) {
            DB::select(
                'SELECT pg_advisory_xact_lock(hashtext(t.k)) FROM jsonb_array_elements_text(?::jsonb) WITH ORDINALITY AS t(k, n) ORDER BY t.n',
                [json_encode(array_map(static fn (int $id): string => "log-lines:{$serverId}:{$id}", $ids), JSON_THROW_ON_ERROR)],
            );
        }
    }

    /**
     * @param  array<int, array{LogChunkRow, list<array<string, mixed>>}>  $batches  the lines (masked, as they are stored) of each scope
     * @return array<int, list<bool>> by the key of the batch, for each line whether it is stored already
     */
    public function known(int $serverId, array $batches): array
    {
        $times = [];

        foreach ($batches as [, $lines]) {
            foreach ($lines as $line) {
                if ($line['stream'] !== 'system' && is_string($line['time'])) {
                    $times[$line['time']] = true;
                }
            }
        }

        $stored = $times === [] ? [] : $this->stored($serverId, array_column($batches, 0), array_keys($times));

        return array_map(static fn (array $batch): array => array_map(
            static fn (array $line): bool => $line['stream'] !== 'system' && isset($stored[self::key($batch[0]->deploymentId, $line)]),
            $batch[1],
        ), $batches);
    }

    /**
     * @param  list<LogChunkRow>  $scopes
     * @param  non-empty-list<string>  $times
     * @return array<string, true>
     */
    private function stored(int $serverId, array $scopes, array $times): array
    {
        $rows = DB::query()
            ->fromRaw('log_chunks c CROSS JOIN LATERAL jsonb_array_elements(c.lines) AS l(e)')
            ->selectRaw("c.deployment_id, l.e->>'time' AS time, l.e->>'stream' AS stream, l.e->>'text' AS text")
            ->whereIn('c.environment_id', array_values(array_unique(array_map(static fn (LogChunkRow $scope): int => $scope->environmentId, $scopes))))
            ->whereIn('c.deployment_id', array_values(array_unique(array_map(static fn (LogChunkRow $scope): int => $scope->deploymentId, $scopes))))
            ->where('c.server_id', $serverId)
            ->where('c.created_at', '>=', CarbonImmutable::parse(min($times))->subSeconds(self::CLOCK_SLACK_SECONDS)->setTimezone(config()->string('app.timezone')))
            // Build, plan and release output is no container's.
            ->whereNot(static fn (Builder $q) => $q->where('c.source_kind', LogSourceKind::Task->value)->where('c.runtime', false))
            ->whereRaw("l.e->>'time' IN (SELECT jsonb_array_elements_text(?::jsonb))", [json_encode($times, JSON_THROW_ON_ERROR)])
            ->get();
        $stored = [];

        foreach ($rows as $row) {
            $stored[self::key(is_numeric($row->deployment_id) ? (int) $row->deployment_id : 0, (array) $row)] = true;
        }

        return $stored;
    }

    /**
     * @param  array<array-key, mixed>  $line
     */
    private static function key(int $deploymentId, array $line): string
    {
        return json_encode([$deploymentId, $line['time'] ?? '', $line['stream'] ?? '', $line['text'] ?? ''], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
