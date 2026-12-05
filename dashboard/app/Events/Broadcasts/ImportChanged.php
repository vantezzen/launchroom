<?php

declare(strict_types=1);

namespace App\Events\Broadcasts;

use App\Broadcasting\BroadcastEvent;
use App\Broadcasting\Channel;
use App\Data\Broadcasts\ImportChangedData;
use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An import run changed (docs/25 §6.4): the run pages, the imports list and
 * the sidebar entry reload instead of polling. Ids and the status only,
 * never a name read from the source or a value.
 */
final readonly class ImportChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $teamId,
        public string $runId,
        public ImportRunStatus $status,
        public ?string $notice = null,
    ) {}

    public static function about(ImportRun $run, ?string $notice = null): void
    {
        $team = $run->team()->value('public_id');

        if (is_string($team)) {
            event(new self($team, $run->public_id, $run->status, $notice));
        }
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [Channel::TeamImports->private($this->teamId)];
    }

    public function broadcastAs(): string
    {
        return BroadcastEvent::ImportChanged->value;
    }

    /**
     * @return array<mixed>
     */
    public function broadcastWith(): array
    {
        return new ImportChangedData($this->teamId, $this->runId, $this->status, $this->notice)->toArray();
    }
}
