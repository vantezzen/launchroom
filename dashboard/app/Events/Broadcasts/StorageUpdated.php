<?php

declare(strict_types=1);

namespace App\Events\Broadcasts;

use App\Broadcasting\BroadcastEvent;
use App\Broadcasting\Channel;
use App\Data\Broadcasts\StorageUpdatedData;
use App\Models\Storage\Storage;
use App\Models\Team;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A team's storage changed (D170): a disk was set up, went missing, was
 * found or tested, or an old copy was deleted. A nudge only: no data.
 */
final readonly class StorageUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $teamId,
        public ?string $storageId = null,
    ) {}

    public static function about(Storage $storage): void
    {
        self::team($storage->team_id, $storage);
    }

    public static function team(int $teamId, ?Storage $storage = null): void
    {
        $team = Team::query()->whereKey($teamId)->value('public_id');

        if (is_string($team)) {
            event(new self($team, $storage?->public_id));
        }
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [Channel::TeamStorage->private($this->teamId)];
    }

    public function broadcastAs(): string
    {
        return BroadcastEvent::StorageUpdated->value;
    }

    /**
     * @return array<mixed>
     */
    public function broadcastWith(): array
    {
        return new StorageUpdatedData($this->teamId, $this->storageId)->toArray();
    }
}
