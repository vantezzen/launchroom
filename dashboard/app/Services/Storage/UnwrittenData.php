<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Moves\MovePlaceData;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Models\Backups\RestoreRun;
use App\Models\Imports\ImportRun;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\Volume;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * What restores and imports that are still open will write on a server
 * (D170, contract §10): two of them planned after each other don't get the
 * same room.
 */
final readonly class UnwrittenData
{
    /**
     * @return array<int, int> bytes by storage id (0: the server's built-in disk)
     */
    public function on(Server $server): array
    {
        $runs = RestoreRun::query()
            ->whereIn('status', RestoreRunStatus::nonTerminal())
            ->whereNotNull('expected_bytes')
            // In place without another storage it replaces about as much as it writes.
            ->where(static fn (Builder $query) => $query->whereNotNull('storage_choice')->orWhereNotNull('server_replacement_id')->orWhereColumn('target_service_instance_id', '!=', 'source_service_instance_id'))
            ->get();
        $out = [];

        foreach ($runs as $run) {
            $volume = Volume::query()
                ->where('service_instance_id', $run->target_service_instance_id)
                ->where('server_id', $server->id)
                ->when($run->volume_id !== null, static fn ($query) => $query->whereKey($run->volume_id))
                ->orderBy('id')
                ->first();

            if (! $volume instanceof Volume) {
                continue;
            }

            $id = ($run->storage_choice === null ? $volume->storage_id : VolumePlaces::storage($run->team_id, $run->storage_choice)?->id) ?? 0;
            $out[$id] = ($out[$id] ?? 0) + ($run->expected_bytes ?? 0);
        }

        foreach ($this->arriving($server) as $place) {
            $id = VolumePlaces::storage($server->team_id, $place->to)->id ?? 0;
            $out[$id] = ($out[$id] ?? 0) + ($place->bytes ?? 0);
        }

        // Imports from another platform go to the server's built-in disk.
        $importing = $this->importing($server);

        if ($importing > 0) {
            $out[0] = ($out[0] ?? 0) + $importing;
        }

        return $out;
    }

    private function importing(Server $server): int
    {
        $bytes = 0;
        $runs = ImportRun::query()
            ->where('team_id', $server->team_id)
            ->whereIn('status', [ImportRunStatus::Running->value, ImportRunStatus::NeedsYou->value])
            ->with('items')
            ->get();

        foreach ($runs as $run) {
            $here = [];

            foreach ($run->plan->projects ?? [] as $project) {
                if ($project->fit->serverId === $server->public_id) {
                    $here[$project->key] = true;
                }
            }

            foreach ($run->items as $item) {
                if (isset($here[$item->project_key]) && in_array($item->kind, [ImportItemKind::Database, ImportItemKind::Volume], true) && ! $item->status->isSettled()) {
                    $bytes += max(0, ($item->expected_bytes ?? 0) - ($item->copied_bytes ?? 0));
                }
            }
        }

        return $bytes;
    }

    /**
     * What open server moves still bring to $server.
     *
     * @return list<MovePlaceData>
     */
    private function arriving(Server $server): array
    {
        $items = ServerMoveItem::query()
            ->whereHas('move', static fn (Builder $move) => $move->where('target_server_id', $server->id)->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::underway())))
            ->whereIn('status', MoveItemStatus::arriving())
            ->get();

        return array_merge(...array_values($items->map(static fn (ServerMoveItem $item): array => array_values($item->places->items()))->all()));
    }
}
