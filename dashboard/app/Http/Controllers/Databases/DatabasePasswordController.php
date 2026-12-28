<?php

declare(strict_types=1);

namespace App\Http\Controllers\Databases;

use App\Actions\Databases\ContinueDatabasePasswordChange;
use App\Actions\Databases\StartDatabasePasswordChange;
use App\Data\Databases\ContinueDatabasePasswordInput;
use App\Data\Databases\DatabasePasswordData;
use App\Http\Controllers\Controller;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\Databases\DatabasePasswordView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Another password for a managed database (D180, docs/14 §20). No password
 * is ever part of a request or an answer.
 */
final class DatabasePasswordController extends Controller
{
    public function show(ServiceInstance $serviceInstance, DatabasePasswordView $view): DatabasePasswordData
    {
        Gate::authorize('changeDatabasePassword', $serviceInstance);

        return $view->for($serviceInstance) ?? abort(404);
    }

    public function store(Request $request, ServiceInstance $serviceInstance, #[CurrentUser] User $user, StartDatabasePasswordChange $start, DatabasePasswordView $view): DatabasePasswordData
    {
        Gate::authorize('changeDatabasePassword', $serviceInstance);

        $start->handle($serviceInstance, $user, $this->auditActor($request, $user));

        return $view->for($serviceInstance->refresh()) ?? abort(404);
    }

    public function continue(Request $request, ServiceInstance $serviceInstance, ContinueDatabasePasswordInput $input, #[CurrentUser] User $user, ContinueDatabasePasswordChange $continue, DatabasePasswordView $view): DatabasePasswordData
    {
        Gate::authorize('changeDatabasePassword', $serviceInstance);

        $continue->handle($serviceInstance, $input->putBack, $this->auditActor($request, $user));

        return $view->for($serviceInstance->refresh()) ?? abort(404);
    }
}
