<?php

declare(strict_types=1);

namespace App\Data\Moves;

use App\Data\Servers\DeviceData;
use App\Enums\Moves\HandoverPhase;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Moves\VolumeTakeover;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A move that copies nothing, for its panel (D170, docs/14 §13.8). */
#[TypeScript]
final class HandoverData extends Data
{
    /**
     * @param  list<ServerMoveItemData>  $items
     */
    public function __construct(
        public string $id,
        public ServerMoveScope $scope,
        public ServerMoveStatus $status,
        public HandoverPhase $phase,
        public string $storage,
        public string $source,
        public string $target,
        public DeviceData $sourceDevice,
        public DeviceData $targetDevice,
        public bool $backupFirst,
        public array $items,
        /** Why it stopped. */
        public ?string $error,
        /** The target got the disk, but the check failed: "Try again". */
        public bool $canRetry,
        public bool $canCancel,
        /** It arrived, and what is left are services that didn't start. */
        public bool $canClose,
        /** The source went offline before it let go. */
        public bool $asksOff,
        /** A database waits up to 150 seconds in case the source runs after all (contract-2 §3.8). */
        public bool $waitsForSource,
        /** A person said that the source is off: nobody can tell that the disk is free there. */
        public bool $sourceOff,
        public ?CarbonInterface $createdAt,
        public ?CarbonInterface $finishedAt,
    ) {}

    public static function of(ServerMove $move): self
    {
        $move->loadMissing(['source', 'target', 'storage', 'items.serviceInstance.service', 'items.serviceInstance.environment.project']);
        $running = $move->status === ServerMoveStatus::Running;
        $switched = $move->isSwitched();
        $phase = self::phase($move, $switched);
        $busy = array_any($move->items->all(), static fn (ServerMoveItem $item): bool => $item->status->isActive() || $item->status === MoveItemStatus::Pending);

        return new self(
            $move->public_id,
            $move->scope,
            $move->status,
            $phase,
            $move->storage->name ?? 'the storage',
            $move->source->name,
            $move->target->name,
            DeviceData::fromServer($move->source),
            DeviceData::fromServer($move->target),
            $move->backupFirst(),
            array_values($move->items->map(static fn (ServerMoveItem $item): ServerMoveItemData => ServerMoveItemData::fromItem($item, $running))->all()),
            $move->error,
            $move->status->isAdvancing() && $move->error !== null && $move->storage_task_id !== null,
            $running && ! $switched,
            $running && $switched && ! $busy,
            $running && $move->released_at === null && $move->takeover_confirmed_at === null && $move->source->status !== ServerStatus::Online,
            $running && $switched && $busy && VolumeTakeover::query()->open()->where('server_move_id', $move->id)->whereRelation('serviceInstance.service', 'kind', ServiceKind::Database->value)->exists(),
            $move->takeover_confirmed_at !== null,
            $move->created_at,
            $move->finished_at,
        );
    }

    private static function phase(ServerMove $move, bool $switched): HandoverPhase
    {
        $has = static fn (MoveItemStatus ...$statuses): bool => $move->items->contains(static fn (ServerMoveItem $item): bool => in_array($item->status, $statuses, true));

        return match (true) {
            $move->status->isTerminal() => HandoverPhase::Ended,
            $move->status === ServerMoveStatus::Cancelling => HandoverPhase::Returning,
            $switched => HandoverPhase::Starting,
            $has(MoveItemStatus::Stopping) => HandoverPhase::Stopping,
            ! $has(MoveItemStatus::Preparing) => HandoverPhase::Preparing,
            $move->released_at === null => HandoverPhase::Releasing,
            $move->storage_task_id !== null || $move->scope === ServerMoveScope::Service => HandoverPhase::Checking,
            default => HandoverPhase::Attaching,
        };
    }
}
