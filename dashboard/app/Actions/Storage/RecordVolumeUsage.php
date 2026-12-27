<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\VolumeUsageData;
use App\Models\Server;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One size sample per volume and measurement (D172). Servers measure every
 * 30 minutes and repeat the numbers in every report until the next one, so
 * only a new measurement writes. Runs inside RecordReport's transaction,
 * after the new host status was set.
 */
final readonly class RecordVolumeUsage
{
    public function handle(Server $server, ?string $lastMeasuredAt): void
    {
        $breakdown = $server->host_status?->health?->disk;

        if (! $breakdown instanceof DiskBreakdownData || $breakdown->measuredAt === $lastMeasuredAt || $breakdown->volumes === []) {
            return;
        }

        $volumes = Volume::query()
            ->where('team_id', $server->team_id)
            ->onServer($server->id)
            ->whereIn('public_id', array_map(static fn (VolumeUsageData $usage): string => $usage->id, $breakdown->volumes))
            ->get();
        $sizes = LiveVolumeSizes::in($breakdown, $volumes);
        // The dashboard's clock: a server's clock can be wrong.
        $at = CarbonImmutable::now()->startOfMinute()->toIso8601String();
        $rows = [];

        foreach ($volumes as $volume) {
            if (isset($sizes[$volume->public_id])) {
                $rows[] = ['volume_id' => $volume->id, 'at' => $at, 'used_mb' => intdiv($sizes[$volume->public_id], 1024 * 1024), 'server_id' => $server->id, 'storage_id' => $volume->storage_id];
            }
        }

        DB::table('volume_usage_samples')->upsert($rows, ['volume_id', 'at'], ['used_mb', 'server_id', 'storage_id']);
    }
}
