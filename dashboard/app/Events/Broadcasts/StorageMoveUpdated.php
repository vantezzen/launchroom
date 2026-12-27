<?php

declare(strict_types=1);

namespace App\Events\Broadcasts;

use App\Broadcasting\BroadcastEvent;
use App\Broadcasting\Channel;
use App\Data\Broadcasts\StorageMoveUpdatedData;
use App\Models\Storage\StorageMove;
use App\Models\Team;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A service's move to another storage took a step (D170). A nudge only: no data.
 */
final readonly class StorageMoveUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $teamId,
        public string $moveId,
    ) {}

    public static function about(StorageMove $move): void
    {
        $team = Team::query()->whereKey($move->team_id)->value('public_id');

        if (is_string($team)) {
            event(new self($team, $move->public_id));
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
        return BroadcastEvent::StorageMoveUpdated->value;
    }

    /**
     * @return array<mixed>
     */
    public function broadcastWith(): array
    {
        return new StorageMoveUpdatedData($this->teamId, $this->moveId)->toArray();
    }
}
