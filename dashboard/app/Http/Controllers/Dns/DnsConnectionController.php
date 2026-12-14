<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dns;

use App\Actions\Dns\ConnectDnsProvider;
use App\Actions\Dns\RemoveDnsConnection;
use App\Actions\Dns\VerifyDnsConnection;
use App\Data\Dns\DnsConnectionInput;
use App\Enums\DnsProvider;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Dns\DnsConnection;
use App\Models\Team;
use App\Models\User;
use App\Queries\Dns\DnsSettingsPage;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → DNS (D156, docs/05 §5.1): the team's Cloudflare token for Set
 * up DNS. One connection per team and provider; it is always the current
 * team's (looked up through it), so other teams' tokens are unreachable.
 */
final class DnsConnectionController extends Controller
{
    public function edit(#[CurrentTeam] Team $team, #[CurrentUser] User $user, DnsSettingsPage $page): Response
    {
        Gate::authorize('viewAny', [DnsConnection::class, $team]);

        return Inertia::render('settings/dns', $page->for($team, $user));
    }

    public function update(Request $request, DnsConnectionInput $input, #[CurrentTeam] Team $team, #[CurrentUser] User $user, ConnectDnsProvider $connect): RedirectResponse
    {
        Gate::authorize('create', [DnsConnection::class, $team]);

        $connection = $connect->handle($team, $input, $user, $this->auditActor($request, $user));
        $count = count($connection->zoneList());

        Toast::success($count === 1
            ? "Connected. launchroom can set up DNS for {$connection->zoneList()[0]->name}."
            : "Connected. launchroom can set up DNS for {$count} zones.");

        return back();
    }

    public function verify(#[CurrentTeam] Team $team, VerifyDnsConnection $verify): RedirectResponse
    {
        $connection = $this->connection($team);
        Gate::authorize('update', $connection);

        $error = $verify->handle($connection);

        if ($error === null) {
            Toast::success('The token works.');
        } else {
            Toast::error($error);
        }

        return back();
    }

    public function destroy(Request $request, #[CurrentTeam] Team $team, #[CurrentUser] User $user, RemoveDnsConnection $remove): RedirectResponse
    {
        $connection = $this->connection($team);
        Gate::authorize('delete', $connection);

        $remove->handle($connection, $this->auditActor($request, $user));

        Toast::success('Disconnected. Delete the token in Cloudflare too, so it stops working there.');

        return back();
    }

    private function connection(Team $team): DnsConnection
    {
        return $team->dnsConnections()->where('provider', DnsProvider::Cloudflare->value)->firstOrFail();
    }
}
