<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use Spatie\LaravelData\Data;

/**
 * Signed response to a lease request (protocol/schema/v1/task-lease.json).
 * `serverId` names the server the tasks are leased to; only sent to
 * launchroomd versions that bind responses (protocol/SIGNING.md §5).
 */
final class TaskLease extends Data implements ProtocolDocument
{
    /**
     * @param  list<Task>  $tasks
     */
    public function __construct(
        public array $tasks,
        public ?string $serverId = null,
    ) {}

    public function toProtocol(): array
    {
        return [
            'apiVersion' => self::API_VERSION,
            'kind' => 'TaskLease',
            ...($this->serverId !== null ? ['serverId' => $this->serverId] : []),
            'tasks' => array_map(static fn (Task $task): array => $task->toProtocol(), $this->tasks),
        ];
    }
}
