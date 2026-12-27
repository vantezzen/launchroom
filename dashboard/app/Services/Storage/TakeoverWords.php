<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Backups\BackupRunStatus;
use App\Models\Backups\BackupRun;
use App\Models\Moves\VolumeTakeover;
use Carbon\CarbonImmutable;

/** What people read when data was used on two servers after a takeover (contract-2 §3.8). */
final class TakeoverWords
{
    public static function title(VolumeTakeover $takeover): string
    {
        $service = $takeover->serviceInstance->service->name;

        return $takeover->running_since === null
            ? "{$service} was running on two servers"
            : "{$service} is running on two servers";
    }

    public static function text(VolumeTakeover $takeover): string
    {
        $service = $takeover->serviceInstance->service->name;
        $from = $takeover->from->name;
        $target = $takeover->volume->server->name ?? 'another server';

        if ($takeover->running_since !== null) {
            return "{$service} is running on two servers. Turn off {$from} now.";
        }

        $backup = BackupRun::query()
            ->where('service_instance_id', $takeover->service_instance_id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where('finished_at', '<=', $takeover->confirmed_at)
            ->max('finished_at');
        $restore = is_string($backup) ? ', or restore the backup from '.CarbonImmutable::parse($backup)->utc()->format('j F, H:i').' UTC' : '';

        return "{$service} was still running on {$from} after {$target} took it over. launchroom stopped it there on {$takeover->stopped_at?->utc()->format('j F, H:i')} UTC. Both may have written to its files, so check the data{$restore}.";
    }
}
