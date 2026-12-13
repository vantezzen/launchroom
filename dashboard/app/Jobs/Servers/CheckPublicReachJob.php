<?php

declare(strict_types=1);

namespace App\Jobs\Servers;

use App\Actions\Servers\RecordPublicReach;
use App\Models\Server;
use App\Services\Dns\EdgeReachability;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Checks whether the internet reaches a server on port 80 (D151, docs/05
 * §4.4): the signed check of its public IPv4, off the request path.
 * Dispatched by the scheduled round, by a report that first says the server
 * is behind NAT, and by reports of a public entry that is still being
 * checked: unique per server. One attempt; the next round retries.
 */
#[Timeout(30)]
#[Tries(1)]
#[UniqueFor(60)]
final class CheckPublicReachJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $serverId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(EdgeReachability $reachability, RecordPublicReach $record): void
    {
        $server = Server::query()->whereKey($this->serverId)->approved()->first();

        if (! $server instanceof Server) {
            return;
        }

        $record->handle($server, $reachability->checkServer($server));
    }
}
