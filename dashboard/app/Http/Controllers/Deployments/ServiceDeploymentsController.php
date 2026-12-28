<?php

declare(strict_types=1);

namespace App\Http\Controllers\Deployments;

use App\Actions\Deployments\RedeployService;
use App\Data\Api\RedeployInput;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Queries\RedeployPreview;
use App\Queries\ServiceDeployments;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Service panel → Deployments (docs/08 §3.4): the active deployment and the
 * history of the service in one environment (`ServiceDeployments`), plus
 * "Redeploy".
 */
final class ServiceDeploymentsController extends Controller
{
    public function index(Project $project, Environment $environment, Service $service, ServiceDeployments $deployments): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('view', $instance);

        return response()->json($deployments->for($instance));
    }

    /** How a redeploy's settings differ from the live version's, for its dialog (D176). */
    public function redeployPreview(Project $project, Environment $environment, Service $service, RedeployPreview $preview): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('deploy', $environment);

        return response()->json(['items' => $preview->for($instance)]);
    }

    public function redeploy(Request $request, Project $project, Environment $environment, Service $service, RedeployInput $input, #[CurrentUser] User $user, RedeployService $redeploy): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('deploy', $environment);

        $created = $redeploy->handle($instance, null, $user, $this->auditActor($request, $user), noCache: $input->noCache);

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }
}
