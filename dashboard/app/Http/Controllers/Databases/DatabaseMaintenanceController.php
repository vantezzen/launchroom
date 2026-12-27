<?php

declare(strict_types=1);

namespace App\Http\Controllers\Databases;

use App\Actions\Databases\CancelDatabaseMaintenance;
use App\Actions\Databases\StartDatabaseMaintenance;
use App\Data\Databases\DatabaseMaintenanceData;
use App\Data\Databases\StartDatabaseMaintenanceInput;
use App\Http\Controllers\Controller;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\Databases\DatabaseMaintenanceView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A managed database's Maintenance settings page (D169, docs/08 §16.1):
 * table sizes, cleaning up and giving space back to the disk.
 */
final class DatabaseMaintenanceController extends Controller
{
    public function show(ServiceInstance $serviceInstance, DatabaseMaintenanceView $view): DatabaseMaintenanceData
    {
        Gate::authorize('maintainDatabase', $serviceInstance);

        return $view->for($serviceInstance) ?? abort(404);
    }

    public function store(Request $request, ServiceInstance $serviceInstance, StartDatabaseMaintenanceInput $input, #[CurrentUser] User $user, StartDatabaseMaintenance $start, DatabaseMaintenanceView $view): DatabaseMaintenanceData
    {
        Gate::authorize('maintainDatabase', $serviceInstance);

        $start->handle($serviceInstance, $input, $user, $this->auditActor($request, $user));

        return $view->for($serviceInstance) ?? abort(404);
    }

    public function cancel(Request $request, ServiceInstance $serviceInstance, #[CurrentUser] User $user, CancelDatabaseMaintenance $cancel, DatabaseMaintenanceView $view): DatabaseMaintenanceData
    {
        Gate::authorize('maintainDatabase', $serviceInstance);

        $cancel->handle($serviceInstance, $this->auditActor($request, $user));

        return $view->for($serviceInstance) ?? abort(404);
    }
}
