<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Servers\DiskForecastData;
use App\Data\Servers\DiskGrowerData;
use App\Data\Storage\StorageServiceData;
use App\Data\Storage\StorageSituation;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageStatus;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageServer;
use App\Models\Storage\StorageSuggestionDismissal;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Queries\Backups\LiveVolumeSizes;
use App\Queries\DiskForecasts;
use App\Queries\ServerDisk;
use App\Services\Storage\OwnDisks;
use App\Services\Storage\StorageConflicts;
use App\Services\Storage\StorageMovePlan;
use App\Support\Servers\DiskForecast;
use Illuminate\Database\Eloquent\Collection;

/**
 * Services that are the reason a disk is filling up (D170). A large service
 * on a disk with room is none: 200 GB on a 2 TB disk is fine. Callers
 * authorize.
 */
final readonly class CrowdedDisks
{
    /** From here the server page warns about its disk too, and a move still has time to copy. */
    public const float FULL = 0.8;

    /** The same share from which D169 names what fills a disk ({@see ServerDisk::cause()}). Moving less than that frees too little. */
    private const float SHARE = 0.2;

    /** A dismissed suggestion returns when the data grew by a quarter… */
    private const float WORSE_DATA = 1.25;

    /** …or half of the space that was free then is gone. Smaller changes are the growth people saw when they dismissed it. */
    private const float WORSE_FREE = 0.5;

    private const int MIB = 1024 * 1024;

    public function __construct(
        private DiskForecasts $forecasts,
        private ServerDisk $disk,
        private StorageUsage $usage,
        private StorageMovePlan $plan,
        private DiskGrowth $growth,
    ) {}

    /**
     * The services to do something about, the fullest disk first, each once.
     *
     * @param  iterable<Server>  $servers  whose built-in disks count
     * @param  Collection<int, Storage>  $storages
     * @param  bool  $dismissed  with those someone dismissed
     * @return list<StorageSituation>
     */
    public function of(int $teamId, iterable $servers, Collection $storages, ?ServiceInstance $only = null, bool $dismissed = false): array
    {
        $disks = $this->crowded($servers, $storages);

        if ($disks === []) {
            return [];
        }

        $services = $this->usage->of($teamId);
        $conflicts = StorageConflicts::of($storages);
        $out = [];

        foreach ($disks as [$on, $total, $free, $forecast]) {
            // On two servers at once: that comes first, and nothing moves from there.
            if ($on instanceof Storage && isset($conflicts[$on->id])) {
                continue;
            }

            $here = $services[($on instanceof Server ? 'server:' : 'storage:').$on->id] ?? [];
            $top = $this->grower($on, $here, $forecast)
                ?? ($on instanceof Server ? $this->onServer($on, $here) : $this->onStorage($on, $here, $total - $free));

            if (! $top instanceof StorageServiceData || isset($out[$top->instanceId]) || ($only instanceof ServiceInstance && $only->public_id !== $top->instanceId)) {
                continue;
            }

            $situation = $this->situation($teamId, $top, $on, $total, $free, $forecast);

            if ($situation instanceof StorageSituation && ($dismissed || ! $this->dismissed($situation))) {
                $out[$top->instanceId] = $situation;
            }
        }

        return array_values($out);
    }

    /**
     * @param  iterable<Server>  $servers
     * @param  Collection<int, Storage>  $storages
     * @return list<array{Server|Storage, int, int, DiskForecastData|null}> disk, total and free bytes, forecast
     */
    private function crowded(iterable $servers, Collection $storages): array
    {
        $disks = [];

        foreach ($servers as $server) {
            // An offline server's numbers are old, and nothing can move there.
            if ($server->status === ServerStatus::Online) {
                $disks[] = [$server, OwnDisks::totalBytes($server), OwnDisks::freeBytes($server)];
            }
        }

        $storages->loadMissing('servers');

        foreach ($storages as $storage) {
            $seen = $storage->status === StorageStatus::Ready ? $storage->servers->first(static fn (StorageServer $row): bool => $row->isReady()) : null;

            if ($seen?->total_mb !== null && $seen->free_mb !== null) {
                $disks[] = [$storage, $seen->total_mb * self::MIB, $seen->free_mb * self::MIB];
            }
        }

        // Below that there is never a forecast, so most teams stop here without a query.
        $disks = array_values(array_filter($disks, static fn (array $disk): bool => $disk[1] !== null && $disk[2] !== null && $disk[1] > 0 && 1 - $disk[2] / $disk[1] >= DiskForecast::MIN_USED));
        $ids = static fn (string $type): array => array_values(array_map(static fn (array $disk): int => $disk[0]->id, array_filter($disks, static fn (array $disk): bool => $disk[0] instanceof $type)));
        $own = $this->forecasts->for($ids(Server::class));
        $extra = $this->forecasts->storages($ids(Storage::class));
        $out = [];

        foreach ($disks as [$on, $total, $free]) {
            $forecast = ($on instanceof Server ? $own : $extra)[$on->id] ?? null;

            if (1 - $free / $total >= self::FULL || $forecast instanceof DiskForecastData) {
                $out[] = [$on, $total, $free, $forecast];
            }
        }

        usort($out, static fn (array $a, array $b): int => $a[2] / $a[1] <=> $b[2] / $b[1]);

        return $out;
    }

    /**
     * On a disk that fills up, the service that makes it grow (D172): moving
     * the largest one would leave the growth where it is.
     *
     * @param  list<StorageServiceData>  $services
     */
    private function grower(Server|Storage $on, array $services, ?DiskForecastData $forecast): ?StorageServiceData
    {
        $grower = $forecast instanceof DiskForecastData ? $this->growth->grower($on, $forecast->perDayMb) : null;

        return $grower instanceof DiskGrowerData ? array_find($services, static fn (StorageServiceData $service): bool => $service->instanceId === $grower->instanceId) : null;
    }

    /**
     * Null when images, the build cache or an old copy take more: a move doesn't fix that.
     *
     * @param  list<StorageServiceData>  $services
     */
    private function onServer(Server $server, array $services): ?StorageServiceData
    {
        $cause = $this->disk->cause($server);

        return $cause?->service === true ? array_find($services, static fn (StorageServiceData $service): bool => $service->href === $cause->href) : null;
    }

    /**
     * @param  list<StorageServiceData>  $services  biggest first
     */
    private function onStorage(Storage $storage, array $services, int $used): ?StorageServiceData
    {
        $top = $services[0] ?? null;

        if ($top?->bytes === null || $top->bytes < $used * self::SHARE) {
            return null;
        }

        $copy = VolumeCopy::query()->where('storage_id', $storage->id)->pending()->max('size_bytes');

        return is_numeric($copy) && (int) $copy > $top->bytes ? null : $top;
    }

    private function situation(int $teamId, StorageServiceData $top, Server|Storage $on, int $total, int $free, ?DiskForecastData $forecast): ?StorageSituation
    {
        $instance = ServiceInstance::query()->where('team_id', $teamId)->where('public_id', $top->instanceId)->with(['service', 'environment.project', 'volumes.storage', 'volumes.server'])->first();

        if (! $instance instanceof ServiceInstance || StorageMove::openFor($instance->id) instanceof StorageMove) {
            return null;
        }

        $server = $on instanceof Server ? $on : $this->plan->server($instance);
        $volumes = array_values($instance->volumes->filter(static fn (Volume $volume): bool => $volume->isPlaced()
            && $volume->storage_id === ($on instanceof Storage ? $on->id : null)
            && ($on instanceof Storage || $volume->server_id === $on->id))->all());

        if (! $server instanceof Server || $server->status !== ServerStatus::Online || $volumes === [] || array_any($volumes, static fn (Volume $volume): bool => $volume->onSeveralServers())) {
            return null;
        }

        $sizes = LiveVolumeSizes::of($volumes);
        $bytes = 0;

        foreach ($volumes as $volume) {
            $size = $sizes[$volume->public_id] ?? $volume->size_bytes;

            if ($size === null) {
                return null;
            }

            $bytes += $size;
        }

        return new StorageSituation($instance, $server, $on instanceof Storage ? $on : null, $volumes, $bytes, $total, $free, $forecast);
    }

    private function dismissed(StorageSituation $now): bool
    {
        $then = StorageSuggestionDismissal::query()->where('service_instance_id', $now->instance->id)->first();

        if (! $then instanceof StorageSuggestionDismissal) {
            return false;
        }

        // Another disk, or the same one with another size, is another situation.
        $same = $then->server_id === $now->server->id && $then->storage_id === $now->storage?->id && abs($then->total_bytes - $now->totalBytes) <= $now->totalBytes * 0.01;

        return $same && $now->dataBytes < $then->data_bytes * self::WORSE_DATA && ($then->free_bytes === 0 || $now->freeBytes > $then->free_bytes * self::WORSE_FREE);
    }
}
