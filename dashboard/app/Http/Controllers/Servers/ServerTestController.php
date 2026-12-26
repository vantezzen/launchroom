<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Actions\Servers\DismissServerTestOffer;
use App\Actions\Servers\RunServerTest;
use App\Enums\ToastType;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Test this server" on the server page, and "Not now" on its one-time
 * offer (D168).
 */
final class ServerTestController extends Controller
{
    public function store(Server $server, #[CurrentUser] User $user, RunServerTest $runServerTest): RedirectResponse
    {
        Gate::authorize('update', $server);

        $runServerTest->handle($server, $user);
        Toast::flash(ToastType::Info, "Testing {$server->name}. The result shows here in about a minute.");

        return back();
    }

    public function dismiss(Server $server, DismissServerTestOffer $dismissServerTestOffer): RedirectResponse
    {
        Gate::authorize('update', $server);

        $dismissServerTestOffer->handle($server);

        return back();
    }
}
