<?php

declare(strict_types=1);

namespace App\Events\Broadcasts;

use App\Broadcasting\BroadcastEvent;
use App\Broadcasting\Channel;
use App\Data\Broadcasts\LogsAppendedData;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Realtime nudge: new log lines were stored for a deployment. One per log
 * batch for all deployments in it: a server's containers share a batch; clients coalesce nudges and
 * fetch the lines after their cursor at most every 200 ms.
 */
final readonly class DeploymentLogsAppended implements ShouldBroadcast
{
    use Dispatchable;

    /**
     * @param  non-empty-list<string>  $deploymentIds
     */
    public function __construct(
        public array $deploymentIds,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(Channel::Deployment->private(...), $this->deploymentIds);
    }

    public function broadcastAs(): string
    {
        return BroadcastEvent::LogsAppended->value;
    }

    /**
     * Nothing: each deployment has its own channel.
     *
     * @return array<mixed>
     */
    public function broadcastWith(): array
    {
        return new LogsAppendedData()->toArray();
    }
}
