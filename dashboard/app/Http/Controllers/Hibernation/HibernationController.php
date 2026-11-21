<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hibernation;

use App\Actions\Hibernation\DismissHibernationRecommendation;
use App\Actions\Hibernation\RequestHibernation;
use App\Actions\Hibernation\SetEnvironmentHibernation;
use App\Actions\Hibernation\SetServiceHibernation;
use App\Data\Hibernation\EnvironmentHibernationData;
use App\Data\Hibernation\EnvironmentHibernationInput;
use App\Data\Hibernation\HibernationTaskInput;
use App\Data\Hibernation\ServiceHibernationData;
use App\Data\Hibernation\SetHibernationData;
use App\Enums\Hibernation\HibernationAction;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Queries\Hibernation\HibernationView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Hibernation (D115, docs/24): a service's setting (Settings → Hibernation,
 * `update` on the instance, applied at once), the recommendation's
 * dismissal, a preview's opt-out (`update` on the environment), and Wake
 * now / Hibernate now (the Start/Stop ability, `deploy`). Every change is
 * audited by its action.
 */
final class HibernationController extends Controller
{
    public function show(Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, HibernationView $view): ServiceHibernationData
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('view', $instance);

        return $view->service($instance, $user);
    }

    public function update(Request $request, Project $project, Environment $environment, Service $service, SetHibernationData $data, #[CurrentUser] User $user, SetServiceHibernation $set, HibernationView $view): ServiceHibernationData
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);
        $instance = $set->handle($instance, $data, $user, $this->auditActor($request, $user));

        return $view->service($instance, $user);
    }

    public function dismiss(Project $project, Environment $environment, Service $service, DismissHibernationRecommendation $dismiss): JsonResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);
        $dismiss->handle($instance);

        return new JsonResponse(null, 204);
    }

    public function wake(Request $request, Project $project, Environment $environment, Service $service, HibernationTaskInput $input, #[CurrentUser] User $user, RequestHibernation $hibernation): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('deploy', $environment);
        $task = $hibernation->handle($environment, $instance, HibernationAction::Wake, $input->force, $user, $this->auditActor($request, $user));

        return new JsonResponse(['task' => $task->public_id], 202);
    }

    public function hibernate(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, RequestHibernation $hibernation): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('deploy', $environment);
        $task = $hibernation->handle($environment, $instance, HibernationAction::Hibernate, false, $user, $this->auditActor($request, $user));

        return new JsonResponse(['task' => $task->public_id], 202);
    }

    public function showEnvironment(Project $project, Environment $environment, #[CurrentUser] User $user, HibernationView $view): EnvironmentHibernationData
    {
        $environment = RouteScope::environment($project, $environment);
        Gate::authorize('view', $environment);

        return $view->environment($environment, $user);
    }

    public function updateEnvironment(Request $request, Project $project, Environment $environment, EnvironmentHibernationInput $input, #[CurrentUser] User $user, SetEnvironmentHibernation $set, HibernationView $view): EnvironmentHibernationData
    {
        $environment = RouteScope::environment($project, $environment);
        Gate::authorize('update', $environment);
        $environment = $set->handle($environment, $input->off, $this->auditActor($request, $user));

        return $view->environment($environment, $user);
    }

    public function wakeEnvironment(Request $request, Project $project, Environment $environment, HibernationTaskInput $input, #[CurrentUser] User $user, RequestHibernation $hibernation): JsonResponse
    {
        $environment = RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);
        $task = $hibernation->handle($environment, null, HibernationAction::Wake, $input->force, $user, $this->auditActor($request, $user));

        return new JsonResponse(['task' => $task->public_id], 202);
    }

    public function hibernateEnvironment(Request $request, Project $project, Environment $environment, #[CurrentUser] User $user, RequestHibernation $hibernation): JsonResponse
    {
        $environment = RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);
        $task = $hibernation->handle($environment, null, HibernationAction::Hibernate, false, $user, $this->auditActor($request, $user));

        return new JsonResponse(['task' => $task->public_id], 202);
    }
}
