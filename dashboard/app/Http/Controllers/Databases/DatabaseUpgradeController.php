<?php

declare(strict_types=1);

namespace App\Http\Controllers\Databases;

use App\Actions\Databases\CancelDatabaseUpgrade;
use App\Actions\Databases\KeepDatabaseUpgrade;
use App\Actions\Databases\RollBackDatabaseUpgrade;
use App\Actions\Databases\StartDatabaseUpgrade;
use App\Data\Databases\DatabaseUpgradeData;
use App\Data\Databases\RollBackDatabaseUpgradeInput;
use App\Data\Databases\StartDatabaseUpgradeInput;
use App\Http\Controllers\Controller;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\Databases\DatabaseUpgradeView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Major version upgrades of a database (D148, docs/14 §15): the Source
 * settings card's data, starting an upgrade, cancelling it before the copy,
 * rolling it back within the window and keeping the new version. Actions
 * work on the instance's open upgrade.
 */
final class DatabaseUpgradeController extends Controller
{
    public function show(ServiceInstance $serviceInstance, #[CurrentUser] User $user, DatabaseUpgradeView $view): DatabaseUpgradeData
    {
        Gate::authorize('viewFor', [DatabaseUpgradeRun::class, $serviceInstance]);

        return $view->for($serviceInstance, $user) ?? abort(404);
    }

    public function store(Request $request, ServiceInstance $serviceInstance, StartDatabaseUpgradeInput $input, #[CurrentUser] User $user, StartDatabaseUpgrade $start, DatabaseUpgradeView $view): DatabaseUpgradeData
    {
        Gate::authorize('create', [DatabaseUpgradeRun::class, $serviceInstance]);

        $start->handle($serviceInstance, $input, $user, $this->auditActor($request, $user));

        return $view->for($serviceInstance, $user) ?? abort(404);
    }

    public function cancel(Request $request, ServiceInstance $serviceInstance, #[CurrentUser] User $user, CancelDatabaseUpgrade $cancel, DatabaseUpgradeView $view): DatabaseUpgradeData
    {
        $run = $this->open($serviceInstance);
        Gate::authorize('manage', $run);

        $cancel->handle($run, $this->auditActor($request, $user));

        return $view->for($serviceInstance, $user) ?? abort(404);
    }

    public function rollback(Request $request, ServiceInstance $serviceInstance, RollBackDatabaseUpgradeInput $input, #[CurrentUser] User $user, RollBackDatabaseUpgrade $rollBack, DatabaseUpgradeView $view): DatabaseUpgradeData
    {
        $run = $this->open($serviceInstance);
        Gate::authorize('manage', $run);

        $rollBack->handle($run, $input->confirmation, $this->auditActor($request, $user));

        return $view->for($serviceInstance, $user) ?? abort(404);
    }

    public function keep(Request $request, ServiceInstance $serviceInstance, #[CurrentUser] User $user, KeepDatabaseUpgrade $keep, DatabaseUpgradeView $view): DatabaseUpgradeData
    {
        $run = $this->open($serviceInstance);
        Gate::authorize('manage', $run);

        $keep->handle($run, $this->auditActor($request, $user));

        return $view->for($serviceInstance, $user) ?? abort(404);
    }

    private function open(ServiceInstance $instance): DatabaseUpgradeRun
    {
        return DatabaseUpgradeRun::openFor($instance->id) ?? abort(404);
    }
}
