<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\CancelStorageMove;
use App\Actions\Storage\ConfirmStorageMoveDowntime;
use App\Actions\Storage\GoBackStorageMove;
use App\Actions\Storage\StartStorageMove;
use App\Data\Storage\ServiceStoragePlanData;
use App\Data\Storage\ServiceStoragePlanQuery;
use App\Data\Storage\StartStorageMoveInput;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Models\User;
use App\Queries\Storage\ServiceStoragePlan;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Moving a service's data to another storage of its server (D170, docs/14 §19). */
final class ServiceStorageController extends Controller
{
    public function plan(ServiceInstance $serviceInstance, ServiceStoragePlanQuery $query, #[CurrentUser] User $user, ServiceStoragePlan $plan): ServiceStoragePlanData
    {
        Gate::authorize('moveData', $serviceInstance);

        return $plan->for($serviceInstance, $user, $query->volumes);
    }

    public function store(Request $request, ServiceInstance $serviceInstance, StartStorageMoveInput $input, #[CurrentUser] User $user, StartStorageMove $start): RedirectResponse
    {
        Gate::authorize('moveData', $serviceInstance);

        $start->handle($serviceInstance, $input, $user, $this->auditActor($request, $user));

        return back();
    }

    public function cancel(Request $request, ServiceInstance $serviceInstance, StorageMove $storageMove, #[CurrentUser] User $user, CancelStorageMove $cancel): RedirectResponse
    {
        $storageMove = RouteScope::storageMove($serviceInstance, $storageMove);
        Gate::authorize('cancel', $storageMove);

        $cancel->handle($storageMove, $this->auditActor($request, $user));

        return back();
    }

    /** "Stop and move": the service may be down for the longer time. */
    public function confirm(Request $request, ServiceInstance $serviceInstance, StorageMove $storageMove, #[CurrentUser] User $user, ConfirmStorageMoveDowntime $confirm): RedirectResponse
    {
        $storageMove = RouteScope::storageMove($serviceInstance, $storageMove);
        Gate::authorize('confirmDowntime', $storageMove);

        $confirm->handle($storageMove, $user, $this->auditActor($request, $user));

        return back();
    }

    public function goBack(Request $request, ServiceInstance $serviceInstance, StorageMove $storageMove, #[CurrentUser] User $user, GoBackStorageMove $goBack): RedirectResponse
    {
        $storageMove = RouteScope::storageMove($serviceInstance, $storageMove);
        Gate::authorize('goBack', $storageMove);

        $goBack->handle($storageMove, $this->auditActor($request, $user));

        return back();
    }
}
