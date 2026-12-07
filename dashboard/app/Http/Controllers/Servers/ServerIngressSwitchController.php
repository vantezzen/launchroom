<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Actions\Servers\Ingress\SwitchServerIngress;
use App\Actions\Servers\Ingress\SwitchServerIngressBack;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Switch now" and "Switch back" of a server installed beside another
 * platform's proxy (D141, docs/05 §4.2).
 */
final class ServerIngressSwitchController extends Controller
{
    public function store(Request $request, Server $server, #[CurrentUser] User $user, SwitchServerIngress $switch): RedirectResponse
    {
        Gate::authorize('switchIngress', $server);
        $switch->handle($server, $this->auditActor($request, $user));
        Toast::success(__('Switching :name to ports 80 and 443.', ['name' => $server->name]));

        return back();
    }

    public function destroy(Request $request, Server $server, #[CurrentUser] User $user, SwitchServerIngressBack $switchBack): RedirectResponse
    {
        Gate::authorize('switchIngress', $server);
        $switchBack->handle($server, $this->auditActor($request, $user));
        Toast::success(__(':name is back beside the other proxy. Start the old proxy again.', ['name' => $server->name]));

        return back();
    }
}
