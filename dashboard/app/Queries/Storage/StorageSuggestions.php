<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Protocol\V1\DbMaintenanceResult;
use App\Data\Services\DatabaseSource;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanRequest;
use App\Data\Storage\StorageSituation;
use App\Data\Storage\StorageSuggestionData;
use App\Data\Storage\StorageTargetData;
use App\Enums\HostingProvider;
use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StorageSizeSource;
use App\Enums\Storage\StorageSpeedRating;
use App\Enums\Storage\StorageSuggestionKind;
use App\Enums\Storage\StorageType;
use App\Enums\Storage\StorageUnavailable;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Models\Volume;
use App\Queries\DiskForecasts;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseMaintenance;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageMovePlan;
use App\Services\Storage\StorageMoveTime;
use App\Services\Storage\StoragePlanner;
use App\Support\Links;
use App\Support\Servers\DeviceClassifier;
use App\Support\Storage\StorageReserve;
use App\Support\Storage\StorageWords;
use App\Support\Storage\SuggestionWords;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What to do about a service that fills up its disk (D170), the first that
 * applies: clean the database up, move it to another storage of its server,
 * name one that isn't good enough, or add storage. Nothing moves by itself:
 * the interface opens the move dialog or "Add storage", and the move plans
 * again when it starts.
 */
final readonly class StorageSuggestions
{
    /** From a quarter unused, cleaning up is worth more than the time it takes and makes the move shorter. */
    private const float RECLAIM_SHARE = 0.25;

    /** Tables change; an older measurement says too little about what cleaning up gives back. */
    private const int MEASURED_DAYS = 7;

    /** Room for this much growth: a new disk that is full again next week helps nobody. */
    private const int GROWTH_DAYS = 30;

    private const int MIB = 1024 * 1024;

    private const int GIB = 1024 * self::MIB;

    public function __construct(
        private CrowdedDisks $crowded,
        private StorageMovePlan $plan,
        private StoragePlanner $planner,
        private StorageMoveTime $time,
        private DiskForecasts $forecasts,
    ) {}

    /**
     * For the Storage page.
     *
     * @return list<StorageSuggestionData>
     */
    public function forTeam(int $teamId, User $user): array
    {
        return $this->visible($this->crowded->of(
            $teamId,
            Server::query()->where('team_id', $teamId)->approved()->orderBy('name')->get(),
            Storage::query()->current()->where('team_id', $teamId)->with('servers')->get(),
        ), $user);
    }

    /**
     * For a server's page: its built-in disk and the storages it uses.
     *
     * @return list<StorageSuggestionData>
     */
    public function forServer(Server $server, User $user): array
    {
        $storages = Storage::query()->declaredOn($server)->with('servers')->get();

        // A shared storage's service can run on another server.
        return array_values(array_filter(
            $this->visible($this->crowded->of($server->team_id, [$server], $storages), $user),
            static fn (StorageSuggestionData $suggestion): bool => $suggestion->serverId === $server->public_id,
        ));
    }

    /**
     * For the page of a server's built-in disk: that disk alone.
     *
     * @return list<StorageSuggestionData>
     */
    public function forBuiltInDisk(Server $server, User $user): array
    {
        return $this->visible($this->crowded->of($server->team_id, [$server], new Collection), $user);
    }

    public function forService(ServiceInstance $instance, User $user): ?StorageSuggestionData
    {
        $situation = $this->situation($instance);

        return $situation instanceof StorageSituation ? $this->visible([$situation], $user)[0] ?? null : null;
    }

    /** What is suggested for $instance now, also when someone dismissed it ($dismissed). */
    public function situation(ServiceInstance $instance, bool $dismissed = false): ?StorageSituation
    {
        $placed = $instance->volumes->filter(static fn (Volume $volume): bool => $volume->isPlaced());

        if ($placed->isEmpty()) {
            return null;
        }

        $placed->loadMissing(['server', 'storage.servers']);
        $servers = [];
        $storages = new Collection;

        foreach ($placed as $volume) {
            if ($volume->storage instanceof Storage) {
                $storages->put($volume->storage->id, $volume->storage);
            } elseif ($volume->server instanceof Server) {
                $servers[$volume->server->id] = $volume->server;
            }
        }

        return $this->crowded->of($instance->team_id, $servers, $storages, $instance, $dismissed)[0] ?? null;
    }

    /** One sentence for an alert about a disk that is or will be full, or nothing. */
    public function line(Server|Storage $disk): string
    {
        $servers = $disk instanceof Server ? [$disk] : [];
        $storages = new Collection($disk instanceof Storage ? [$disk] : []);
        $situation = $this->crowded->of($disk->team_id, $servers, $storages)[0] ?? null;
        $suggestion = $situation instanceof StorageSituation ? $this->suggest($situation) : null;

        return $suggestion instanceof StorageSuggestionData ? $suggestion->line() : '';
    }

    /**
     * Only for people who can act on them.
     *
     * @param  list<StorageSituation>  $situations
     * @return list<StorageSuggestionData>
     */
    private function visible(array $situations, User $user): array
    {
        $gate = Gate::forUser($user);

        return array_values(array_filter(array_map(
            fn (StorageSituation $situation): ?StorageSuggestionData => $gate->allows('moveData', $situation->instance) ? $this->suggest($situation) : null,
            $situations,
        )));
    }

    private function suggest(StorageSituation $situation): ?StorageSuggestionData
    {
        $measured = $this->measured($situation);
        $reclaimable = $measured instanceof DbMaintenanceResult ? $this->reclaimable($measured, $situation->freeBytes) : null;
        $unchecked = $measured === false;

        if ($reclaimable !== null) {
            return $this->data($situation, StorageSuggestionKind::CleanUp, "Clean up {$situation->instance->service->name} first", SuggestionWords::cleanUp($reclaimable), reclaimable: $reclaimable);
        }

        $service = $situation->instance->service;
        $request = $this->plan->request($situation->instance, $situation->server, $situation->volumes);
        $growth = ($situation->forecast->perDayMb ?? 0) * self::GROWTH_DAYS * self::MIB;
        $kind = StorageMovePlan::kind($service->kind);
        $places = $this->withRoom($situation, $request, $growth);
        $good = $kind === StorageItemKind::Database ? array_values(array_filter($places, self::forDatabases(...))) : $places;

        if ($good !== []) {
            $free = max(0, ($good[0]->freeBytes ?? 0) - $this->needed($request));
            $copy = $this->time->copySeconds($situation->server, $situation->dataBytes);

            return $this->data(
                $situation, StorageSuggestionKind::Move, "Move {$service->name} to {$good[0]->name}",
                SuggestionWords::move($service->name, $good[0], $free, StorageMoveTime::expected($copy), StorageMoveTime::longest($service->kind, $copy)),
                $good[0], $free, unchecked: $unchecked,
            );
        }

        // Nothing to add there, and nothing that would help without another server.
        if ($situation->server->storage_unavailable === StorageUnavailable::UnsupportedHost) {
            return null;
        }

        $size = $this->sizeToGet(StorageReserve::needed($situation->dataBytes + $growth));

        return $places !== []
            ? $this->data($situation, StorageSuggestionKind::Unsuitable, "Add a disk for {$service->name}", SuggestionWords::unsuitable($places[0], $size), $places[0], max(0, ($places[0]->freeBytes ?? 0) - $this->needed($request)), size: $size, unchecked: $unchecked)
            : $this->data($situation, StorageSuggestionKind::AddStorage, "Add storage for {$service->name}", SuggestionWords::addStorage($situation->server->name, $size), size: $size, unchecked: $unchecked);
    }

    /**
     * The database's measured tables; false when nobody measured them lately,
     * null when it has no Maintenance.
     */
    private function measured(StorageSituation $situation): DbMaintenanceResult|false|null
    {
        $source = DatabaseMaintenance::source($situation->instance);
        $placement = $source instanceof DatabaseSource ? DatabaseWorkloads::servingPlacement($situation->instance) : null;

        if (! $source instanceof DatabaseSource || ! $placement instanceof Placement || DatabaseMaintenance::unavailable($situation->instance, $source, $placement) !== null) {
            return null;
        }

        $result = DatabaseMaintenance::tasks($placement)->whereNotNull('result->dbMaintenance')->latest('id')->first()?->result?->dbMaintenance;

        return $result instanceof DbMaintenanceResult && CarbonImmutable::parse($result->measuredAt)->gte(now()->subDays(self::MEASURED_DAYS)) ? $result : false;
    }

    /**
     * What a full cleanup would give back when that is much of the database
     * and its tables still fit a second time on the disk, or null.
     */
    private function reclaimable(DbMaintenanceResult $result, int $freeBytes): ?int
    {
        $bytes = 0;

        foreach ($result->tables as $table) {
            $bytes += $table->fullNeedsBytes <= $freeBytes ? $table->reclaimableBytes ?? 0 : 0;
        }

        return $bytes > 0 && $bytes >= $result->databaseBytes * self::RECLAIM_SHARE ? $bytes : null;
    }

    /**
     * Where the data fits with its growth, without that disk being the next
     * one that is too full; the best first.
     *
     * @return list<StoragePlaceData>
     */
    private function withRoom(StorageSituation $situation, StoragePlanRequest $request, int $growth): array
    {
        $grown = new StoragePlanRequest($request->server, $request->purpose, array_map(
            static fn (StoragePlanItem $item, int $index): StoragePlanItem => new StoragePlanItem($item->key, $item->name, $item->kind, ($item->bytes ?? 0) + ($index === 0 ? $growth : 0), StorageSizeSource::Live, current: $item->current),
            $request->items, array_keys($request->items),
        ));
        $here = $situation->storage->public_id ?? StoragePlaceData::OWN;
        $fits = array_map(static fn (StorageTargetData $target): StoragePlaceData => $target->place, array_filter($this->planner->targets($grown), static fn (StorageTargetData $target): bool => $target->place->key !== $here
            && ! $target->current && $target->refusal === null && ! $target->needsConfirmation
            && $target->place->totalBytes !== null && $target->place->freeAfterBytes !== null
            && 1 - $target->place->freeAfterBytes / $target->place->totalBytes < CrowdedDisks::FULL));

        if ($fits === []) {
            return [];
        }

        $filling = $this->filling($situation->server, array_values(array_map(static fn (StoragePlaceData $place): string => $place->key, $fits)));
        $fits = array_values(array_filter($fits, static fn (StoragePlaceData $place): bool => ! isset($filling[$place->key])));
        $database = $request->items[0]->kind === StorageItemKind::Database;
        $order = static fn (StoragePlaceData $place): array => [
            // Files need room, not speed.
            $database && self::forDatabases($place) ? 1 : 0,
            $database && $place->type !== StorageType::Network ? 1 : 0,
            $database ? $place->speed?->rank() ?? -1 : 0,
            $place->freeAfterBytes ?? 0,
        ];
        usort($fits, static fn (StoragePlaceData $a, StoragePlaceData $b): int => $order($b) <=> $order($a));

        return $fits;
    }

    /**
     * Places that fill up soon by themselves.
     *
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    private function filling(Server $server, array $keys): array
    {
        $out = in_array(StoragePlaceData::OWN, $keys, true) && $this->forecasts->for([$server->id]) !== [] ? [StoragePlaceData::OWN => true] : [];
        $storages = Storage::query()->where('team_id', $server->team_id)->whereIn('public_id', $keys)->get()->keyBy('id');
        $ids = array_values($storages->map(static fn (Storage $storage): int => $storage->id)->all());

        foreach (array_keys($this->forecasts->storages($ids)) as $id) {
            $out[(string) $storages->get($id)?->public_id] = true;
        }

        return $out;
    }

    /** Only what a test measured as good enough. Network storage never comes first for a database. */
    private static function forDatabases(StoragePlaceData $place): bool
    {
        return $place->type !== StorageType::Network && $place->locks && in_array($place->speed, [StorageSpeedRating::Fine, StorageSpeedRating::Fast], true);
    }

    private function needed(StoragePlanRequest $request): int
    {
        return array_sum(array_map(static fn (StoragePlanItem $item): int => StorageReserve::needed($item->bytes ?? 0), $request->items));
    }

    /**
     * The disk to get for $bytes, rounded up to a size people order. With
     * them it stays below the share that brings the next suggestion.
     */
    private function sizeToGet(int $bytes): int
    {
        $gb = (int) ceil($bytes / CrowdedDisks::FULL / self::GIB);
        $step = match (true) {
            $gb <= 100 => 10,
            $gb <= 1000 => 50,
            default => 512,
        };

        return max(1, (int) ceil($gb / $step)) * $step * self::GIB;
    }

    private function data(StorageSituation $situation, StorageSuggestionKind $kind, string $title, string $text, ?StoragePlaceData $place = null, ?int $freeAfter = null, ?int $size = null, ?int $reclaimable = null, bool $unchecked = false): StorageSuggestionData
    {
        $all = $situation->instance->volumes->filter(static fn (Volume $volume): bool => $volume->isPlaced())->count();
        $provider = $size === null ? null : $this->guide($situation->server);

        return new StorageSuggestionData(
            instanceId: $situation->instance->public_id,
            service: $situation->instance->service->name,
            kind: $kind,
            title: $title,
            text: implode(' ', array_filter([SuggestionWords::reason($situation), $text, $unchecked ? SuggestionWords::checkFirst() : null])),
            serverId: $situation->server->public_id,
            target: $place?->key,
            targetName: $place?->name,
            freeAfterBytes: $freeAfter,
            volumes: $all === count($situation->volumes) ? null : array_map(static fn (Volume $volume): string => $volume->public_id, $situation->volumes),
            reclaimableBytes: $reclaimable,
            sizeBytes: $size,
            maintenanceHref: $kind === StorageSuggestionKind::CleanUp || $unchecked ? Links::serviceSettings($situation->instance, 'maintenance') : null,
            guide: $size === null ? null : 'servers/'.($provider?->storageGuide() ?? HostingProvider::GENERAL_STORAGE_GUIDE),
            guideProvider: $provider?->label(),
            unavailable: $size === null || DeclaredStorages::supported($situation->server) ? null : StorageWords::unavailableHint($situation->server->name, $situation->server->storage_unavailable),
        );
    }

    /** The provider whose guide fits. A dedicated server may not take its provider's cloud disks, so it gets the general one. */
    private function guide(Server $server): ?HostingProvider
    {
        $device = DeviceClassifier::classify($server->facts->hardware);

        return $device->virtualized && $device->provider?->storageGuide() !== null ? $device->provider : null;
    }
}
