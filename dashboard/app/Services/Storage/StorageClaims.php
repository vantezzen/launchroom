<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\StorageClaim;
use App\Data\Protocol\V1\VolumeClaim;
use App\Data\Protocol\V1\VolumeSpec;
use App\Data\Protocol\V1\VolumeTakenOver;
use App\Enums\DaemonFeature;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\Storage\ClaimMode;
use App\Enums\WorkloadFailureCode;
use App\Models\Moves\VolumeTakeover;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Support\Protocol\Limits;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Which server uses a volume on a storage several servers reach (D170,
 * docs/03 §14). Each server writes its claims into a file of its own there
 * and starts nothing on a volume another one claims. The dashboard's own
 * placement comes first; this also holds for a server that starts from its
 * saved state while it can't reach the dashboard.
 */
final readonly class StorageClaims
{
    /**
     * The volumes with their claims: every one on a storage that counts as shared.
     *
     * @param  list<VolumeSpec>  $volumes
     * @return list<VolumeSpec>
     */
    public function on(Server $server, array $volumes): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (VolumeSpec $volume): ?string => $volume->storage, $volumes), is_string(...))));

        if ($ids === [] || ! $server->supportsDaemonFeature(DaemonFeature::StorageClaims)) {
            return $volumes;
        }

        $shared = Storage::query()->where('team_id', $server->team_id)->whereIn('public_id', $ids)->get()
            ->filter(static fn (Storage $storage): bool => $storage->isShared())
            ->keyBy('public_id');

        if ($shared->isEmpty()) {
            return $volumes;
        }

        $claimed = array_filter($volumes, static fn (VolumeSpec $volume): bool => $volume->storage !== null && $shared->has($volume->storage));
        $rows = Volume::query()
            ->where('team_id', $server->team_id)
            ->whereIn('public_id', array_values(array_map(static fn (VolumeSpec $volume): string => $volume->id, $claimed)))
            ->with('serviceInstance.service')
            ->get()
            ->keyBy('public_id');
        $takeovers = $this->takeovers(array_values($rows->map(static fn (Volume $volume): int => $volume->id)->all()));

        foreach ($claimed as $spec) {
            $volume = $rows->get($spec->id);
            $spec->claim = new VolumeClaim($volume?->onSeveralServers() === true ? ClaimMode::Shared : ClaimMode::Exclusive, $volume->claim_epoch ?? 1, $volume instanceof Volume && ! $volume->onSeveralServers() ? $takeovers[$volume->id] ?? null : null, $volume?->serviceInstance->service->kind === ServiceKind::Database);
        }

        return $volumes;
    }

    /**
     * The server each volume was taken from while that one was off, as a
     * person confirmed; the latest when there were several.
     *
     * @param  list<int>  $volumes
     * @return array<int, string> volume id => the server's public id
     */
    private function takeovers(array $volumes): array
    {
        $out = [];

        foreach (VolumeTakeover::query()->open()->whereIn('volume_id', $volumes)->with(['from', 'volume'])->orderBy('id')->get() as $takeover) {
            if ($takeover->volume->server_id !== $takeover->from_server_id) {
                $out[$takeover->volume_id] = $takeover->from->public_id;
            }
        }

        return $out;
    }

    /**
     * Databases that were taken from $server while it was off, as a person
     * confirmed: it ends what still runs on them (contract-2 §3.8). Never for
     * a planned move, and never for a volume the server has again.
     *
     * @return list<VolumeTakenOver>
     */
    public function takenOver(Server $server): array
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::StorageClaims)) {
            return [];
        }

        $declared = Storage::query()->declaredOn($server)->pluck('id')->all();
        $out = [];

        foreach (VolumeTakeover::query()->open()->where('from_server_id', $server->id)->whereIn('storage_id', $declared)->with(['volume.server', 'volume.storage', 'serviceInstance.service'])->orderBy('volume_id')->limit(Limits::TAKEN_OVER)->get() as $takeover) {
            $volume = $takeover->volume;

            if ($takeover->serviceInstance->service->kind === ServiceKind::Database && $volume->storage_id === $takeover->storage_id && $volume->storage?->isShared() === true && $volume->server instanceof Server && $volume->server_id !== $server->id) {
                $out[] = new VolumeTakenOver($volume->public_id, $volume->dockerName(), $volume->storage->public_id, $volume->claim_epoch, $volume->server->public_id);
            }
        }

        return $out;
    }

    /**
     * Servers that were removed or replaced and used a storage $server uses
     * too. What they claimed there counts no more, newest first.
     *
     * @return list<string>
     */
    public function goneServers(Server $server): array
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::StorageClaims)) {
            return [];
        }

        $ids = Server::query()
            ->where('team_id', $server->team_id)
            ->where('status', ServerStatus::Revoked->value)
            ->whereIn('id', StorageServer::query()->select('server_id')
                ->whereIn('storage_id', Storage::query()->declaredOn($server)->select('id')))
            ->latest('revoked_at')
            ->orderByDesc('id')
            ->limit(Limits::GONE_SERVERS)
            ->pluck('public_id')
            ->all();
        $ids = array_values(array_filter($ids, is_string(...)));
        sort($ids);

        return $ids;
    }

    /**
     * Whether $server claims data on a shared storage but no longer says it
     * can. An older launchroomd would start it without looking who else does.
     */
    public static function lost(Server $server): bool
    {
        if ($server->supportsDaemonFeature(DaemonFeature::StorageClaims)) {
            return false;
        }

        $rows = StorageServer::query()->where('server_id', $server->id)->whereNotNull('claims')->with('storage')->get()->keyBy('storage_id');

        if ($rows->isEmpty()) {
            return false;
        }

        return Volume::query()->onServer($server->id)->whereIn('storage_id', $rows->keys()->all())->get()
            ->contains(static fn (Volume $volume): bool => $rows->get($volume->storage_id)?->storage->isShared() === true
                && array_any($rows->get($volume->storage_id)->claims?->items() ?? [], static fn (StorageClaim $claim): bool => $claim->server === $server->public_id && $claim->name === $volume->dockerName()));
    }

    /**
     * The servers $row's server saw claiming $name since $epoch, itself and
     * removed ones left out. An older epoch is a server that lets go.
     *
     * @return list<string> names
     */
    public static function others(StorageServer $row, string $name, int $epoch = 1): array
    {
        $row->loadMissing('server');
        $ids = [];

        foreach ($row->claims?->items() ?? [] as $claim) {
            if ($claim->name === $name && $claim->epoch >= $epoch && $claim->server !== $row->server->public_id) {
                $ids[] = $claim->server;
            }
        }

        if ($ids === []) {
            return [];
        }

        /** @var list<string> $names */
        $names = Server::query()->where('team_id', $row->server->team_id)->notRevoked()->whereIn('public_id', $ids)->orderBy('name')->pluck('name')->all();

        return $names;
    }

    /**
     * The words people see for a workload that waits for another server.
     *
     * @param  string|null  $claimedBy  that server's public id; an older launchroomd doesn't say it
     */
    public static function words(int $teamId, WorkloadFailureCode $code, ?string $message, ?string $claimedBy = null): ?string
    {
        if ($code !== WorkloadFailureCode::StorageClaimed) {
            return $message;
        }

        // Refused for another reason, or an older launchroomd that names nobody.
        if ($claimedBy === null) {
            return 'Waiting: this data can’t be used on this server yet.';
        }

        $server = Server::query()->where('team_id', $teamId)->where('public_id', $claimedBy)->first();

        return $server instanceof Server && ($server->status === ServerStatus::Revoked || VolumeTakeover::query()->open()->where('from_server_id', $server->id)->exists())
            ? "Waiting to make sure {$server->name} has stopped."
            : 'Waiting: '.($server->name ?? 'another server').' still uses this data.';
    }

    /**
     * Data on a shared storage that another server claims as well, although
     * it belongs to the one that reported it. Nothing running is stopped.
     *
     * @return array<int, list<string>> storage id => names of the servers
     */
    public static function conflicts(): array
    {
        $rows = StorageServer::query()
            ->whereNotNull('claims')
            ->whereHas('storage', static fn (Builder $storage) => $storage->whereNull('removed_at'))
            ->with(['storage', 'server'])
            ->orderBy('id')
            ->get()
            ->filter(static fn (StorageServer $row): bool => $row->storage->isShared() && $row->server->status !== ServerStatus::Revoked);
        $out = [];

        foreach ($rows as $row) {
            $volumes = Volume::query()->where('storage_id', $row->storage_id)->where('server_id', $row->server_id)->get();

            foreach ($volumes as $volume) {
                $others = self::others($row, $volume->dockerName(), $volume->claim_epoch);

                if ($others !== []) {
                    $out[$row->storage_id] = array_values(array_unique([...$out[$row->storage_id] ?? [], $row->server->name, ...$others]));
                }
            }
        }

        return $out;
    }
}
