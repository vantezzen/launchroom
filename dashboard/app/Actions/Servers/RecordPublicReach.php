<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Enums\Servers\PublicEntryStatus;
use App\Models\Server;
use App\Services\Dns\ReachabilityResult;
use Illuminate\Support\Facades\DB;

/**
 * Stores the outcome of the signed check of a server's public IPv4 on port
 * 80 (D151, docs/05 §4.4) and advances a public entry: a passed check moves
 * the edge role of the team's servers behind NAT to it, a check still
 * failing five minutes after approval marks it unreachable (it keeps being
 * checked and moves once it passes).
 */
final readonly class RecordPublicReach
{
    /** Ports opening and Caddy starting take a moment after joining. */
    private const int GRACE_MINUTES = 5;

    public function __construct(
        private MovePublicEntry $move,
    ) {}

    public function handle(Server $server, ReachabilityResult $result): Server
    {
        return DB::transaction(function () use ($server, $result): Server {
            $server = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            $server->forceFill([
                'public_reachable' => $result->reached,
                'public_reach_checked_at' => now(),
                'public_reach_error' => $result->reached ? null : mb_substr($result->error ?? 'the check failed', 0, 255),
            ])->save();

            if ($result->reached && in_array($server->public_entry, [PublicEntryStatus::Checking, PublicEntryStatus::Unreachable], true)) {
                $this->move->handle($server);
            } elseif (! $result->reached && $server->public_entry === PublicEntryStatus::Checking
                && $server->approved_at !== null && $server->approved_at->lt(now()->subMinutes(self::GRACE_MINUTES))) {
                $server->transitionPublicEntry(PublicEntryStatus::Unreachable);
            }

            return $server->refresh();
        });
    }
}
