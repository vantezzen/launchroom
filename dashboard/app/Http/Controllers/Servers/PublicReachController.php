<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Actions\Servers\RecordPublicReach;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Services\Dns\EdgeReachability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * POST /servers/{server}/public-reach: "Check again" on the note of a
 * server the internet can't reach, or of a public entry being set up
 * (D151). Runs the signed check now (5 s at most) and records it.
 */
final class PublicReachController extends Controller
{
    public function __invoke(Server $server, EdgeReachability $reachability, RecordPublicReach $record): RedirectResponse
    {
        Gate::authorize('update', $server);

        $result = $reachability->checkServer($server);
        $record->handle($server, $result);

        if ($result->reached) {
            Toast::success(__(':server answers from the internet.', ['server' => $server->name]));
        } else {
            Toast::warning(__('The internet still can’t reach :server: :reason.', ['server' => $server->name, 'reason' => $result->error ?? __('the check failed')]));
        }

        return back();
    }
}
