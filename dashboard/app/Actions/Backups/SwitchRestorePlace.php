<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use App\Actions\Servers\RenderNodeState;
use App\Enums\Storage\VolumeCopyReason;
use App\Models\Backups\RestoreRun;
use App\Models\Server;
use App\Models\Volume;
use App\Services\Storage\DataSizes;
use App\Services\Storage\VolumePlaces;

/**
 * A restore into a service that puts its data on another storage (D170,
 * docs/14 §19.4): the service's volume points at an empty place there and
 * the old location becomes a kept copy. A restore that fails afterwards
 * goes back to it, because it was never changed.
 *
 * Callers own the transaction and hold the service.
 */
final readonly class SwitchRestorePlace
{
    public function __construct(
        private RenderNodeState $render,
    ) {}

    public function handle(RestoreRun $run, Volume $volume, Server $server): void
    {
        $volume->loadMissing(['serviceInstance', 'storage']);
        $storage = VolumePlaces::storage($run->team_id, $run->storage_choice);
        $bytes = DataSizes::live($volume->serviceInstance, [$volume])[$volume->public_id]->bytes ?? null;
        $run->forceFill(['from_name' => $volume->dockerName(), 'from_storage_id' => $volume->storage_id, 'switched_at' => now()]);
        VolumePlaces::remember($volume, $server->id, $volume->dockerName(), $volume->storage_id, VolumeCopyReason::Restored, $bytes);
        VolumePlaces::point($volume, $server->id, $storage?->id);
        $this->render->handle($server);
        $version = Server::query()->whereKey($server->id)->value('desired_version');
        $run->forceFill(['switched_version' => is_numeric($version) ? (int) $version : null])->save();
    }
}
