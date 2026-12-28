<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Canvas\AddService;
use App\Actions\Services\RemoveService;
use App\Data\Canvas\AddServiceData;
use App\Enums\ServiceKind;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Connection;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Models\Variable;
use App\Support\StartHint;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Adding a service from the canvas, and staging its removal.
 */
final class ServiceController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, AddServiceData $data, #[CurrentUser] User $user, AddService $addService): RedirectResponse
    {
        Gate::authorize('create', [Service::class, $project]);
        RouteScope::environment($project, $environment);

        if (($data->connectTo ?? []) !== []) {
            Gate::authorize('create', [Connection::class, $project]);
        }

        // An external service's values are variables (D159).
        if (($data->values ?? []) !== []) {
            Gate::authorize('writeAny', [Variable::class, $project->team_id]);
        }

        $service = $addService->handle($project, $environment, $data, $user, $this->auditActor($request, $user));

        Toast::success($data->kind === ServiceKind::External
            ? "{$service->name} added. Connected apps get its values with their next deploy."
            : (($data->connectTo ?? []) === []
            ? "{$service->name} added. ".StartHint::for($environment)
            : "{$service->name} added and connected. ".StartHint::for($environment)));

        return to_route('projects.services.show', [$project, $environment, $service, 'settings']);
    }

    public function destroy(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, RemoveService $removeService): RedirectResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('delete', $instance);

        $removeService->handle($instance, $this->auditActor($request, $user));

        Toast::success("{$service->name} is removed when you apply. Its volumes are kept.");

        return to_route('projects.canvas', [$project, $environment]);
    }
}
