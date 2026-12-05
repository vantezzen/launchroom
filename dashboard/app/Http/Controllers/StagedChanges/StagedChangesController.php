<?php

declare(strict_types=1);

namespace App\Http\Controllers\StagedChanges;

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\DiscardChanges;
use App\Data\Api\DeployEnvironmentInput;
use App\Data\StagedChanges\DiscardChangesData;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use App\Queries\ProjectShell;
use App\Queries\RecentRevisions;
use App\Queries\StagedChangesView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staged changes (docs/06 §4): the pill summary, the review page, Deploy and
 * Discard (all or per item).
 */
final class StagedChangesController extends Controller
{
    public function show(Project $project, Environment $environment, StagedChangesView $view, RecentRevisions $revisions): Response
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('view', $environment);

        return Inertia::render('projects/changes', [
            ...ProjectShell::props($project, $environment),
            'changes' => $view->get($environment, withBlockers: true),
            'revisions' => $revisions->for($environment),
        ]);
    }

    /**
     * The pill's summary (JSON). `?blockers=1` also resolves every reference
     * (the Deploy dialog shows what would refuse the deploy before submitting).
     */
    public function summary(Request $request, Project $project, Environment $environment, StagedChangesView $view): JsonResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('view', $environment);

        return response()->json($view->get($environment, withBlockers: $request->boolean('blockers')))->header('Cache-Control', 'no-store');
    }

    public function deploy(Request $request, Project $project, Environment $environment, DeployEnvironmentInput $input, #[CurrentUser] User $user, DeployEnvironment $deploy, StagedChangesView $view): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);

        $staged = $view->get($environment);
        $shortGap = array_slice(array_values(array_filter((array) $request->input('shortGap', []), is_string(...))), 0, 64);
        $result = $deploy->handle($environment, $user, $this->auditActor($request, $user), $input->revisionMessage(), holdTraffic: $input->stage, shortGap: $shortGap);

        Toast::success(self::appliedMessage($staged->count, count($result->deployments), $staged->neverDeployed));

        // From the review sheet on the canvas: stay and watch the nodes redeploy (flows §5).
        if ($request->boolean('stay')) {
            return back();
        }

        return to_route('deployments.project', ['project' => $project->public_id, 'environment' => $environment->public_id]);
    }

    /**
     * "Applying 3 changes" (design-system §3.3 words: Apply, never revision
     * or "deploy to apply"); the first deploy of an environment names the
     * services it starts.
     */
    public static function appliedMessage(int $changes, int $deployments, bool $first): string
    {
        $services = $deployments === 1 ? '1 service' : "{$deployments} services";

        if ($first) {
            return "Deploying {$services}.";
        }

        $count = $changes === 1 ? '1 change' : "{$changes} changes";

        return $deployments === 0
            ? "Applied {$count}. No service needed a restart."
            : "Applying {$count}.";
    }

    public function discard(Request $request, Project $project, Environment $environment, DiscardChangesData $data, #[CurrentUser] User $user, DiscardChanges $discard): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);
        $count = $discard->handle($environment, $data->paths, $this->auditActor($request, $user));

        Toast::success($count === 1 ? 'Discarded 1 change.' : "Discarded {$count} changes.");

        return back();
    }
}
