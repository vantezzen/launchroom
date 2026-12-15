<?php

declare(strict_types=1);

namespace App\Actions\Servers;

use App\Jobs\RenderServerNodeState;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A server runs a newer NodeState version than this dashboard ever rendered
 * for it: the control plane was restored from a backup taken before its
 * last renders (docs/14 §5.2). launchroomd only accepts strictly newer
 * versions, so without this every new render would be ignored (and
 * answered 304) until the numbers caught up by themselves.
 *
 * Raises `desired_version` to what the server applied and queues a render,
 * which publishes the restored database's state as the next version even
 * when its content didn't change (RenderNodeState). The caller must not
 * count the old version as applied: its content isn't this database's.
 *
 * A compromised launchroomd could report any number, so a jump of more
 * than MAX_CATCH_UP is refused (logged, the server keeps waiting); it only
 * ever affects that server's own versions.
 */
final readonly class CatchUpDesiredVersion
{
    public const int MAX_CATCH_UP = 1_000_000;

    /**
     * @return int|null the new desired version, or null when nothing changed
     */
    public function handle(Server $server, int $applied): ?int
    {
        return DB::transaction(function () use ($server, $applied): ?int {
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();

            if ($applied <= $server->desired_version) {
                return null;
            }

            if ($applied - $server->desired_version > self::MAX_CATCH_UP) {
                Log::warning('A server reports a NodeState version far beyond what this dashboard rendered; not catching up.', [
                    'server' => $server->public_id,
                    'applied' => $applied,
                    'desired' => $server->desired_version,
                ]);

                return null;
            }

            Log::warning('A server runs a newer NodeState than this dashboard knows (restored control plane?); publishing the current state after it.', [
                'server' => $server->public_id,
                'applied' => $applied,
                'desired' => $server->desired_version,
            ]);

            $server->forceFill(['desired_version' => $applied])->save();
            dispatch(new RenderServerNodeState($server->id))->afterCommit();

            return $applied;
        });
    }
}
