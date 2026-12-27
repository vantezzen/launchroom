<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Moves\CancelServerMove;
use App\Actions\Moves\ConfirmSourceOff;
use App\Actions\Moves\RedirectHandover;
use App\Actions\Moves\RetryHandover;
use App\Actions\Moves\RetryMoveItem;
use App\Actions\Moves\StartStorageServerMove;
use App\Data\Moves\HandoverPlanData;
use App\Data\Moves\HandoverPlanQuery;
use App\Data\Moves\StartStorageServerMoveData;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Services\Moves\HandoverPlanner;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Moving a disk, or a service on shared storage, to another server without copying (D170, docs/14 §13.8). */
final class HandoverController extends Controller
{
    public function diskPlan(Storage $storage, HandoverPlanQuery $query, HandoverPlanner $planner): HandoverPlanData
    {
        Gate::authorize('update', $storage);

        return $planner->disk($storage, $this->server($storage->team_id, $query->target));
    }

    public function moveDisk(Request $request, Storage $storage, StartStorageServerMoveData $input, #[CurrentUser] User $user, StartStorageServerMove $start): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $start->handle($storage, $this->target($storage->team_id, $input->target), $input, $user, $this->auditActor($request, $user));

        return back();
    }

    public function servicePlan(ServiceInstance $serviceInstance, HandoverPlanQuery $query, HandoverPlanner $planner): HandoverPlanData
    {
        Gate::authorize('moveData', $serviceInstance);

        return $planner->service($serviceInstance, $this->server($serviceInstance->team_id, $query->target));
    }

    public function moveService(Request $request, ServiceInstance $serviceInstance, StartStorageServerMoveData $input, #[CurrentUser] User $user, StartStorageServerMove $start): RedirectResponse
    {
        Gate::authorize('moveData', $serviceInstance);

        $start->handle($serviceInstance, $this->target($serviceInstance->team_id, $input->target), $input, $user, $this->auditActor($request, $user));

        return back();
    }

    public function cancel(Request $request, ServerMove $move, #[CurrentUser] User $user, CancelServerMove $cancel): RedirectResponse
    {
        Gate::authorize('update', RouteScope::handover($move));

        $cancel->handle($move, $this->auditActor($request, $user));

        return back();
    }

    public function confirmOff(Request $request, ServerMove $move, #[CurrentUser] User $user, ConfirmSourceOff $confirm): RedirectResponse
    {
        Gate::authorize('update', RouteScope::handover($move));

        $confirm->handle($move, $user, $this->auditActor($request, $user));

        return back();
    }

    public function retry(ServerMove $move, RetryHandover $retry): RedirectResponse
    {
        Gate::authorize('update', RouteScope::handover($move));

        $retry->handle($move);

        return back();
    }

    public function retryItem(Request $request, ServerMove $move, ServerMoveItem $item, #[CurrentUser] User $user, RetryMoveItem $retry): RedirectResponse
    {
        Gate::authorize('update', RouteScope::handover($move));

        $retry->handle($move, RouteScope::moveItem($move, $item), $this->auditActor($request, $user));

        return back();
    }

    /** "Use it here instead", from the disk $server found. */
    public function redirect(Request $request, ServerMove $move, Server $server, #[CurrentUser] User $user, RedirectHandover $redirect): RedirectResponse
    {
        Gate::authorize('update', RouteScope::handover($move));
        Gate::authorize('create', [Storage::class, $server]);

        $redirect->handle($move, $server, $this->auditActor($request, $user));

        return back();
    }

    private function server(int $teamId, ?string $id): ?Server
    {
        return $id === null ? null : Server::query()->where('team_id', $teamId)->where('public_id', $id)->first();
    }

    private function target(int $teamId, string $id): Server
    {
        return Server::query()->where('team_id', $teamId)->where('public_id', $id)->firstOrFail();
    }
}
