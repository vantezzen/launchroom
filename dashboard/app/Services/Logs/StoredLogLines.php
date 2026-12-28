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

    public function hold(int $serverId, int $deploymentId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["log-lines:{$serverId}:{$deploymentId}"]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines  masked, as they are stored
     * @return list<bool> for each line, whether it is stored already
     */
    public function known(int $serverId, LogChunkRow $scope, array $lines): array
    {
        $times = [];

        foreach ($lines as $line) {
            if ($line['stream'] !== 'system' && is_string($line['time'])) {
                $times[$line['time']] = true;
            }
        }

        if ($times === []) {
            return array_map(static fn (): bool => false, $lines);
        }

        $times = array_keys($times);
        $stored = [];

        $rows = DB::query()
            ->fromRaw('log_chunks c CROSS JOIN LATERAL jsonb_array_elements(c.lines) AS l(e)')
            ->selectRaw("l.e->>'time' AS time, l.e->>'stream' AS stream, l.e->>'text' AS text")
            ->where('c.environment_id', $scope->environmentId)
            ->where('c.deployment_id', $scope->deploymentId)
            ->where('c.server_id', $serverId)
            ->where('c.created_at', '>=', CarbonImmutable::parse(min($times))->subSeconds(self::CLOCK_SLACK_SECONDS)->setTimezone(config()->string('app.timezone')))
            // Build, plan and release output is no container's.
            ->whereNot(static fn (Builder $q) => $q->where('c.source_kind', LogSourceKind::Task->value)->where('c.runtime', false))
            ->whereRaw("l.e->>'time' IN (SELECT jsonb_array_elements_text(?::jsonb))", [json_encode($times, JSON_THROW_ON_ERROR)])
            ->get();

        foreach ($rows as $row) {
            $stored[self::key((array) $row)] = true;
        }

        return array_map(static fn (array $line): bool => $line['stream'] !== 'system' && isset($stored[self::key($line)]), $lines);
    }

    /**
     * @param  array<array-key, mixed>  $line
     */
    private static function key(array $line): string
    {
        return json_encode([$line['time'] ?? '', $line['stream'] ?? '', $line['text'] ?? ''], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
