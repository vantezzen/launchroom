<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanData;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Data\Storage\StorageTargetData;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageSizeSource;
use App\Enums\Storage\StorageSpeedRating;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageStatus;
use App\Enums\Storage\StorageType;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\StorageServer;
use App\Support\Storage\StorageNetwork;
use App\Support\Storage\StorageReserve;
use App\Support\Storage\StorageSpeed;
use App\Support\Storage\StorageWords;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where data goes on a server and whether it fits (D170, contract §10).
 * Reads only. Every flow that puts data on a server asks it twice: when it
 * is shown, and again under the lock when it starts.
 */
final readonly class StoragePlanner
{
    /**
     * A database dump leaves out indexes and dead rows, so the restored
     * database is bigger. Three times is a cautious guess, not a
     * measurement; `backup_runs.live_bytes` replaces it for new backups.
     */
    public const int DUMP_FACTOR = 3;

    private const int MIB = 1024 * 1024;

    private const float TIGHT = 0.1;

    public function __construct(
        private UnwrittenData $unwritten,
    ) {}

    public function plan(StoragePlanRequest $request): StoragePlanData
    {
        return $this->on($request, $this->places($request));
    }

    /**
     * The places of the server as choices for the whole request, with why
     * one can't be picked.
     *
     * @return list<StorageTargetData>
     */
    public function targets(StoragePlanRequest $request): array
    {
        $places = $this->places($request);
        $suggested = $this->on($request, $places)->items[0]->suggested ?? null;
        $out = [];

        foreach ($places as $key => $place) {
            $plan = $this->on($request->allOn($key), $places);
            $current = $request->items !== [] && array_all($plan->items, static fn (StoragePlanItemData $item): bool => $item->refusal === StoragePlanRefusal::SameStorage);
            // Data that is there already stays; the rest decides.
            $refused = $current ? null : array_find($plan->items, static fn (StoragePlanItemData $item): bool => $item->refusal instanceof StoragePlanRefusal && $item->refusal !== StoragePlanRefusal::SameStorage);

            $out[] = new StorageTargetData(
                place: $plan->place($key) ?? $place,
                suggested: $suggested === $key,
                recommended: $suggested === $key && $this->measured($request, $places, $key),
                current: $current,
                refusal: $refused?->refusalText,
                warnings: array_map(StorageWords::planWarning(...), $plan->warnings()),
                needsConfirmation: $plan->needsConfirmation,
            );
        }

        return $out;
    }

    /** The place with the most room for a request's only item, for data that is thrown away again; null when it fits nowhere. */
    public function roomiest(StoragePlanRequest $request): ?string
    {
        $places = $this->places($request);
        $fits = array_filter($places, fn (StoragePlaceData $place): bool => $this->on($request->allOn($place->key), $places)->ok);
        uasort($fits, static fn (StoragePlaceData $a, StoragePlaceData $b): int => ($b->freeBytes ?? 0) <=> ($a->freeBytes ?? 0));

        return array_key_first($fits);
    }

    /**
     * @param  array<string, StoragePlaceData>  $places
     */
    private function on(StoragePlanRequest $request, array $places): StoragePlanData
    {
        /** @var array<string, int> $taken bytes the plan puts on each place */
        $taken = [];
        $items = [];
        $known = Storage::query()->where('team_id', $request->server->team_id)->whereIn('public_id', array_filter(array_map(static fn (StoragePlanItem $item): ?string => $item->chosen, $request->items)))->with('servers')->get()->keyBy('public_id');

        foreach ($request->items as $item) {
            $needed = StorageReserve::needed($item->bytes ?? 0) * ($item->twice ? 2 : 1);
            $suggested = $this->suggest($request, $item, $places, $taken, $needed);
            $target = $item->chosen ?? $suggested;
            $place = $target === null ? null : $places[$target] ?? null;
            [$refusal, $warnings] = $place instanceof StoragePlaceData
                ? $this->check($request, $item, $place, $taken[$place->key] ?? 0, $needed)
                : [$this->unknownPlace($request->server, $target, $target === null ? null : $known->get($target)), []];

            if ($place instanceof StoragePlaceData && $refusal !== StoragePlanRefusal::SameStorage) {
                $taken[$place->key] = ($taken[$place->key] ?? 0) + $needed;
            }

            $items[] = new StoragePlanItemData(
                key: $item->key,
                name: $item->name,
                suggested: $suggested,
                chosen: $item->chosen,
                bytes: $item->bytes,
                source: $item->source,
                estimate: $item->source === StorageSizeSource::Snapshot,
                neededBytes: $needed,
                warnings: $warnings,
                refusal: $refusal,
                refusalText: $refusal instanceof StoragePlanRefusal ? StorageWords::planRefusal(
                    $refusal,
                    $place->name ?? $known->get((string) $target)->name ?? 'This storage',
                    $request->server->name,
                    $needed + StorageReserve::bytes($place->totalBytes ?? 0),
                    $place === null || $place->freeBytes === null ? null : max(0, $place->freeBytes - (($taken[$place->key] ?? $needed) - $needed)),
                    $item->kind === StorageItemKind::Bucket && $place?->attributes === false,
                ) : null,
            );
        }

        return new StoragePlanData(
            items: $items,
            places: array_values(array_map(static fn (StoragePlaceData $place): StoragePlaceData => new StoragePlaceData(
                $place->key, $place->name, $place->type, $place->totalBytes, $place->freeBytes,
                $place->freeBytes === null ? null : max(0, $place->freeBytes - ($taken[$place->key] ?? 0)),
                $place->speed, $place->state, $place->conflict, $place->filesystem, $place->attributes, $place->locks, $place->open,
            ), $places)),
            ok: array_all($items, static fn (StoragePlanItemData $item): bool => ! $item->refusal instanceof StoragePlanRefusal),
            needsConfirmation: array_any($items, static fn (StoragePlanItemData $item): bool => array_any($item->warnings, static fn (StoragePlanWarning $warning): bool => $warning->needsConfirmation())),
        );
    }

    /**
     * @return array{StoragePlanRefusal|null, list<StoragePlanWarning>}
     */
    private function check(StoragePlanRequest $request, StoragePlanItem $item, StoragePlaceData $place, int $taken, int $needed): array
    {
        $own = $place->type === StorageType::Own;
        $refusal = match (true) {
            $item->current === $place->key => StoragePlanRefusal::SameStorage,
            $own => null,
            ! DeclaredStorages::supported($request->server) => StoragePlanRefusal::UnsupportedServer,
            $place->conflict => StoragePlanRefusal::Conflict,
            $place->state !== StorageState::Ready => StoragePlanRefusal::StorageMissing,
            $item->kind !== StorageItemKind::Files && $place->filesystem !== null && StorageNetwork::unsuitableForDatabases($place->filesystem) => StoragePlanRefusal::Unsuitable,
            $item->kind === StorageItemKind::Bucket && ! $place->attributes => StoragePlanRefusal::Unsuitable,
            default => null,
        };

        if ($refusal instanceof StoragePlanRefusal) {
            return [$refusal, []];
        }

        $warnings = [];
        $unknown = $item->bytes === null && $item->source !== StorageSizeSource::Empty;

        if ($unknown) {
            if (! $request->purpose->allowsUnknownSize()) {
                return [StoragePlanRefusal::SizeUnknown, []];
            }

            $warnings[] = StoragePlanWarning::SizeUnknown;
        }

        if ($item->source === StorageSizeSource::Snapshot) {
            $warnings[] = StoragePlanWarning::Estimate;
        }

        if ($place->freeBytes !== null && $item->source !== StorageSizeSource::Empty) {
            $free = $place->freeBytes - $taken - StorageReserve::bytes($place->totalBytes ?? 0);
            // Only where the data is now is anything emptied first.
            $replaces = $item->usedBefore === $place->key ? $item->replacesBytes : 0;

            if ($needed > $free) {
                $atLeast = $item->atLeastBytes === null ? $needed : StorageReserve::needed($item->atLeastBytes) * ($item->twice ? 2 : 1);

                if ($atLeast <= $free) {
                    $warnings[] = StoragePlanWarning::EstimateTooBig;
                } elseif ($needed <= $free + $replaces) {
                    $warnings[] = StoragePlanWarning::FitsAfterEmptying;
                } else {
                    return [StoragePlanRefusal::NoSpace, []];
                }
            }

            if ($place->totalBytes !== null && $place->freeBytes + $replaces - $taken - $needed < $place->totalBytes * self::TIGHT) {
                $warnings[] = StoragePlanWarning::Tight;
            }
        }

        if ($place->open) {
            $warnings[] = StoragePlanWarning::FirewallOff;
        }

        if ($item->kind === StorageItemKind::Database) {
            if ($place->type === StorageType::Network) {
                $warnings[] = StoragePlanWarning::NetworkDatabase;
            }

            if (! $place->locks) {
                $warnings[] = StoragePlanWarning::NoLock;
            }

            if ($place->speed === StorageSpeedRating::Slow) {
                $warnings[] = StoragePlanWarning::Slow;
            } elseif (! $place->speed instanceof StorageSpeedRating && ! $own) {
                $warnings[] = StoragePlanWarning::UnknownSpeed;
            }
        }

        return [null, $warnings];
    }

    /**
     * The place it used before when it is there; else for a database the
     * fastest with room, for files the one with the most room. An untested
     * disk counts as fast as any: a missing test says nothing against it,
     * and people add disks to keep data off the server's own.
     *
     * @param  array<string, StoragePlaceData>  $places
     * @param  array<string, int>  $taken
     */
    private function suggest(StoragePlanRequest $request, StoragePlanItem $item, array $places, array $taken, int $needed): ?string
    {
        $fits = array_filter($places, function (StoragePlaceData $place) use ($request, $item, $taken, $needed): bool {
            [$refusal, $warnings] = $this->check($request, $item, $place, $taken[$place->key] ?? 0, $needed);

            return ! $refusal instanceof StoragePlanRefusal && array_all($warnings, static fn (StoragePlanWarning $warning): bool => ! $warning->needsConfirmation());
        });

        if ($item->usedBefore !== null && isset($fits[$item->usedBefore])) {
            return $item->usedBefore;
        }

        $free = static fn (StoragePlaceData $place): int => ($place->freeBytes ?? 0) - ($taken[$place->key] ?? 0);
        $speed = static fn (StoragePlaceData $place): int => match ($place->speed) {
            StorageSpeedRating::Fast => 3,
            StorageSpeedRating::Fine => 2,
            null => $place->type === StorageType::Disk ? 3 : 1,
            StorageSpeedRating::Slow => 0,
        };
        $extra = static fn (StoragePlaceData $place): int => $place->type === StorageType::Own ? 0 : 1;
        $tested = static fn (StoragePlaceData $place): int => $place->speed instanceof StorageSpeedRating ? 1 : 0;

        uasort($fits, static fn (StoragePlaceData $a, StoragePlaceData $b): int => $item->kind === StorageItemKind::Database
            ? [$speed($b), $extra($b), $tested($b), $free($b)] <=> [$speed($a), $extra($a), $tested($a), $free($a)]
            : $free($b) <=> $free($a));

        return array_key_first($fits);
    }

    /**
     * Whether something measured speaks for the place the request's first
     * item is suggested on. Data that has a place needs a better one; new
     * data one that was compared with the others.
     *
     * @param  array<string, StoragePlaceData>  $places
     */
    private function measured(StoragePlanRequest $request, array $places, string $key): bool
    {
        $item = $request->items[0] ?? null;

        if ($item === null || $item->usedBefore === $key) {
            return $item !== null;
        }

        $place = $places[$key];
        $others = $item->current !== null && isset($places[$item->current])
            ? [$places[$item->current]]
            : array_values(array_filter($places, static fn (StoragePlaceData $other): bool => $other->key !== $key && $other->state === StorageState::Ready && ! $other->conflict));

        if ($item->kind !== StorageItemKind::Database) {
            return $place->freeBytes !== null && $others !== [] && array_all($others, static fn (StoragePlaceData $other): bool => $other->freeBytes !== null && $other->freeBytes < $place->freeBytes);
        }

        return $place->speed instanceof StorageSpeedRating && $others !== [] && array_all($others, static fn (StoragePlaceData $other): bool => $other->speed instanceof StorageSpeedRating
            && ($item->current === null ? $other->speed->rank() <= $place->speed->rank() : $other->speed->rank() < $place->speed->rank()));
    }

    private function unknownPlace(Server $server, ?string $target, ?Storage $storage): StoragePlanRefusal
    {
        return match (true) {
            $target === null => StoragePlanRefusal::NoSpace,
            ! DeclaredStorages::supported($server) => StoragePlanRefusal::UnsupportedServer,
            $storage instanceof Storage && $storage->status === StorageStatus::Ready => StoragePlanRefusal::WrongServer,
            default => StoragePlanRefusal::StorageMissing,
        };
    }

    /**
     * The server's built-in disk and every storage it uses, by key, with what
     * open moves still write there taken off.
     *
     * @return array<string, StoragePlaceData>
     */
    private function places(StoragePlanRequest $request): array
    {
        $server = $request->server;
        $pending = $this->pending($server);
        $minus = static fn (?int $free, int $bytes): ?int => $free === null ? null : max(0, $free - $bytes);
        $places = [StoragePlaceData::OWN => new StoragePlaceData(
            StoragePlaceData::OWN,
            "{$server->name}’s built-in disk",
            StorageType::Own,
            OwnDisks::totalBytes($server),
            $minus(OwnDisks::freeBytes($server), $pending[0] ?? 0),
            null,
            OwnDisks::speed($server),
            StorageState::Ready,
        )];
        $storages = Storage::query()->declaredOn($server)->with('servers')->orderBy('name')->get();
        $conflicts = StorageConflicts::of($storages);

        foreach ($storages as $storage) {
            $seen = $storage->seenBy($server->id);

            if (! $seen instanceof StorageServer) {
                continue;
            }

            $places[$storage->public_id] = new StoragePlaceData(
                $storage->public_id,
                $storage->name,
                $storage->isNetwork() ? StorageType::Network : StorageType::Disk,
                $seen->total_mb === null ? null : $seen->total_mb * self::MIB,
                $minus($seen->free_mb === null ? null : $seen->free_mb * self::MIB, $pending[$storage->id] ?? 0),
                null,
                $storage->speed === null ? null : StorageSpeed::rate($storage->speed->disk),
                $seen->state,
                isset($conflicts[$storage->id]),
                $storage->filesystem,
                $storage->checks?->xattr !== false && $storage->nfs_version !== NfsVersion::V41,
                $storage->checks?->lock !== false,
                $seen->kind === StorageKind::Nfs && NetworkStorages::firewallOff($server),
            );
        }

        return $places;
    }

    /**
     * What open moves, restores and imports haven't written yet, by storage
     * id (0: the built-in disk).
     *
     * @return array<int, int>
     */
    private function pending(Server $server): array
    {
        $rows = StorageMoveVolume::query()
            ->whereHas('move', static fn (Builder $move) => $move->where('server_id', $server->id)->whereIn('status', [StorageMoveStatus::Copying, StorageMoveStatus::Stopping, StorageMoveStatus::Finishing]))
            ->with('move')
            ->get();
        $out = [];

        foreach ($rows as $row) {
            if ($row->passes === 0) {
                $id = $row->move->to_storage_id ?? 0;
                $out[$id] = ($out[$id] ?? 0) + max(0, StorageReserve::needed($row->source_bytes ?? 0) - ($row->copied_bytes ?? 0));
            }
        }

        foreach ($this->unwritten->on($server) as $id => $bytes) {
            $out[$id] = ($out[$id] ?? 0) + StorageReserve::needed($bytes);
        }

        return $out;
    }
}
