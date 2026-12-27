<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Actions\Mesh\RejoinMesh;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Models\User;
use App\Services\Mesh\Exceptions\HeadscaleUnavailable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * POST /servers/{server}/rejoin-mesh: "Connect again" on a server that lost
 * its login to the private network (docs/05 §2).
 */
final class ServerMeshRejoinController extends Controller
{
    public function __invoke(Request $request, Server $server, #[CurrentUser] User $user, RejoinMesh $rejoin): RedirectResponse
    {
        Gate::authorize('update', $server);

        try {
            $rejoin->handle($server->id, $this->auditActor($request, $user));
        } catch (HeadscaleUnavailable) {
            Toast::error(__('The private network’s coordinator doesn’t answer. Try again in a minute.'));

            return back();
        } catch (DomainRuleViolation $e) {
            Toast::error($e->getMessage());

            return back();
        }

        Toast::success(__(':server gets a new login. That takes about a minute.', ['server' => $server->name]));

        return back();
    }
}
