<?php

declare(strict_types=1);

namespace App\Listeners\Teams;

use App\Events\Account\AccountSessionsEnded;
use App\Events\Teams\MemberAccessChanged;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drops the member's realtime connections when their access shrank or ended
 * (docs/09 R7): their subscriptions were authorized under the old access,
 * and Reverb never re-checks them. Every private subscription carries the
 * user id (UserBoundPusherBroadcaster), so Reverb closes each of their
 * sockets; open tabs reconnect and subscribe again under the current access.
 * The same happens when a credential change signed out the user's other
 * sessions (AccountSessionsEnded, docs/09 R10): a signed-out session's
 * socket would otherwise keep its subscriptions; reconnecting needs a
 * current session. Best effort: an unreachable Reverb is logged, never
 * fails the change.
 */
final readonly class DisconnectRealtimeOnAccessChange
{
    public function __construct(
        private BroadcastFactory $broadcast,
    ) {}

    public function handle(MemberAccessChanged $event): void
    {
        $this->terminate($event->userId);
    }

    public function handleSessionsEnded(AccountSessionsEnded $event): void
    {
        $this->terminate($event->userId);
    }

    private function terminate(int $userId): void
    {
        try {
            $broadcaster = $this->broadcast->connection();

            if (! $broadcaster instanceof PusherBroadcaster) {
                return;
            }

            $broadcaster->getPusher()->terminateUserConnections((string) $userId);
        } catch (Throwable $e) {
            Log::warning('Could not end a member’s realtime connections after an access change.', ['user' => $userId, 'error' => $e->getMessage()]);
        }
    }
}
