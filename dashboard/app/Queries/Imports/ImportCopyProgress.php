<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Enums\LogSourceKind;
use App\Models\LogChunk;

/**
 * How many bytes the copies of an import have moved (docs/25 §6, the
 * transfer bars): the newest `::progress::` line of op `import` in each
 * task's newest log chunk (launchroomd writes them while it downloads and
 * restores, docs/14 §12.3), on one bar across a copy's stages.
 */
final class ImportCopyProgress
{
    private const string PREFIX = '::progress:: ';

    /**
     * @param  list<int>  $taskIds
     * @return array<int, int> task id => bytes so far
     */
    public function bytes(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $newest = LogChunk::query()
            ->whereIn('daemon_task_id', $taskIds)
            ->where('source_kind', LogSourceKind::Task->value)
            ->selectRaw('max(id) as id')
            ->groupBy('daemon_task_id');
        $out = [];

        foreach (LogChunk::query()->whereIn('id', $newest)->get(['id', 'daemon_task_id', 'lines']) as $chunk) {
            $bytes = self::parse($chunk->lines);

            if ($bytes !== null && $chunk->daemon_task_id !== null) {
                $out[$chunk->daemon_task_id] = $bytes;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{time: string, stream: string, text: string, level?: string}>  $lines
     */
    public static function parse(array $lines): ?int
    {
        foreach (array_reverse($lines) as $line) {
            if (! str_starts_with($line['text'], self::PREFIX)) {
                continue;
            }

            $json = json_decode(substr($line['text'], strlen(self::PREFIX)), true);

            if (is_array($json) && ($json['v'] ?? null) === 1 && ($json['op'] ?? null) === 'import' && is_int($json['bytes'] ?? null) && $json['bytes'] >= 0) {
                return self::onOneBar($json['bytes'], $json);
            }
        }

        return null;
    }

    /**
     * A copy that moves its bytes more than once (a download then the
     * restore, a parallel dump then the restore) numbers its stages, each
     * on the same total: stage s of n covers that share of the bar, so it
     * never starts at 0 again (launchroomd `ProgressLine.stage`, D145).
     *
     * @param  array<mixed>  $line
     */
    private static function onOneBar(int $bytes, array $line): int
    {
        $stage = $line['stage'] ?? null;
        $stages = $line['stages'] ?? null;
        $total = $line['totalBytes'] ?? null;

        if (! is_int($stage) || ! is_int($stages) || ! is_int($total) || $stages < 2 || $stage < 1 || $stage > $stages || $total <= 0) {
            return $bytes;
        }

        return intdiv(($stage - 1) * $total + min($bytes, $total), $stages);
    }
}
