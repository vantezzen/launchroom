<?php

declare(strict_types=1);

namespace App\Http\Controllers\Deployments;

use App\Actions\Deployments\ApplyFailureFix;
use App\Actions\Deployments\CancelDeployment;
use App\Actions\Deployments\ProvideRequiredSecrets;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\RollbackDeployment;
use App\Actions\Deployments\SkipDeploymentChecks;
use App\Actions\Deployments\UndoSettingsChange;
use App\Data\Api\RedeployInput;
use App\Data\Deployments\DeploymentDetailData;
use App\Data\Deployments\DeploymentImpactData;
use App\Data\Deployments\FailureFixData;
use App\Data\Deployments\LogPageData;
use App\Data\Deployments\ProvideSecretsData;
use App\Enums\FailureFixAction;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use App\Queries\DeploymentDetailView;
use App\Queries\DeploymentImpact;
use App\Queries\DeploymentLogs;
use App\Queries\ProjectShell;
use App\Queries\RollbackPreview;
use App\Support\Variables\VariableKey;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Deployment detail page and its actions (docs/08 §3.5).
 */
final class DeploymentController extends Controller
{
    public function show(Project $project, Environment $environment, Deployment $deployment, DeploymentDetailView $view, DeploymentLogs $logs, DeploymentImpact $impact): Response
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('view', $deployment);

        return Inertia::render('projects/deployments/show', [
            ...ProjectShell::props($project, $environment),
            // Lazy: a live deploy reloads `detail` on every status event
            // without building the first page of lines again.
            'detail' => static fn (): DeploymentDetailData => $view->get($deployment),
            'logs' => static fn (): LogPageData => $logs->page($deployment),
            // "Since this deploy" (docs/08 §12): its own prop, so status
            // reloads of `detail` don't recompute it.
            'impact' => static fn (): ?DeploymentImpactData => $impact->for($deployment),
        ]);
    }

    public function rollback(Request $request, Project $project, Environment $environment, Deployment $deployment, #[CurrentUser] User $user, RollbackDeployment $rollback): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('rollback', $deployment);

        $created = $rollback->handle($deployment, $user, $this->auditActor($request, $user));
        Toast::success('Rolling back. Database migrations are not reverted.');

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }

    /**
     * What a rollback to $deployment changes for its service (D118): the
     * rollback dialog's diff.
     */
    public function rollbackPreview(Project $project, Environment $environment, Deployment $deployment, RollbackPreview $preview): JsonResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('rollback', $deployment);

        return response()->json($preview->for($deployment));
    }

    public function redeploy(Request $request, Project $project, Environment $environment, Deployment $deployment, RedeployInput $input, #[CurrentUser] User $user, RedeployService $redeploy): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('redeploy', $deployment);

        $deployment->loadMissing('serviceInstance');
        $created = $redeploy->handle($deployment->serviceInstance, $deployment, $user, $this->auditActor($request, $user), noCache: $input->noCache);

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }

    /**
     * "Fix and redeploy" on an explained failure (flows §6): stages the
     * suggested setting; deploys it when nothing else is staged.
     */
    public function fix(Request $request, Project $project, Environment $environment, Deployment $deployment, FailureFixData $data, #[CurrentUser] User $user, ApplyFailureFix $fix): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        $deployment->loadMissing('serviceInstance');
        Gate::authorize('update', $deployment->serviceInstance);
        Gate::authorize('deploy', $environment);

        $created = $fix->handle($deployment, $data, $user, $this->auditActor($request, $user));

        if ($data->action === FailureFixAction::FreeDisk) {
            Toast::success('launchroom is freeing space on the server. Deploy again once it is done.');

            return back();
        }

        if (! $created instanceof Deployment) {
            Toast::success('Fix staged. Other changes are staged too: review and apply them together.');

            return to_route('staged-changes.show', [$project->public_id, $environment->public_id]);
        }

        Toast::success($data->action === FailureFixAction::ShortGap ? 'Deploying. The current copy stops first, a few seconds offline.' : 'Fix staged and deploying.');

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }

    /**
     * "Undo this change" on a deployment that failed after a settings
     * change (D176): deploys the live version's settings again, or only
     * stages them next to other staged changes.
     */
    public function undo(Request $request, Project $project, Environment $environment, Deployment $deployment, #[CurrentUser] User $user, UndoSettingsChange $undo): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        $deployment->loadMissing('serviceInstance');
        Gate::authorize('update', $deployment->serviceInstance);
        Gate::authorize('deploy', $environment);

        $created = $undo->handle($deployment, $user, $this->auditActor($request, $user));

        if (! $created instanceof Deployment) {
            Toast::success('Undo staged. Other changes are staged too: review and apply them together.');

            return to_route('staged-changes.show', [$project->public_id, $environment->public_id]);
        }

        Toast::success('Change undone and deploying.');

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }

    /**
     * "Save and deploy" on a deployment that stopped for required secrets
     * (D118): saves them as secret variables; deploys when nothing else is
     * staged.
     */
    public function provideSecrets(Request $request, Project $project, Environment $environment, Deployment $deployment, ProvideSecretsData $data, #[CurrentUser] User $user, ProvideRequiredSecrets $provide): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        $deployment->loadMissing('serviceInstance');
        Gate::authorize('update', $deployment->serviceInstance);
        Gate::authorize('deploy', $environment);

        foreach (array_keys($data->values) as $name) {
            if (! VariableKey::isValid((string) $name)) {
                throw ValidationException::withMessages(['values' => 'That isn’t a variable name.']);
            }
        }

        $created = $provide->handle($deployment, $data->values, $user, $this->auditActor($request, $user));
        $count = count($data->values);

        if (! $created instanceof Deployment) {
            Toast::success(($count === 1 ? 'Secret saved.' : 'Secrets saved.').' Other changes are staged too: review and apply them together.');

            return to_route('staged-changes.show', [$project->public_id, $environment->public_id]);
        }

        Toast::success(($count === 1 ? 'Secret saved' : 'Secrets saved').' and deploying.');

        return to_route('deployments.show', [$project->public_id, $environment->public_id, $created->public_id]);
    }

    /**
     * Deploy now: a push waiting for its commit's checks starts without
     * them (D111, docs/06 §2.5).
     */
    public function skipChecks(Request $request, Project $project, Environment $environment, Deployment $deployment, #[CurrentUser] User $user, SkipDeploymentChecks $skip): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('skipChecks', $deployment);

        $skip->handle($deployment, $user, $this->auditActor($request, $user));
        Toast::success('Deploying without waiting for checks.');

        return back();
    }

    public function cancel(Request $request, Project $project, Environment $environment, Deployment $deployment, #[CurrentUser] User $user, CancelDeployment $cancel): RedirectResponse
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('cancel', $deployment);

        $cancel->handle($deployment, $this->auditActor($request, $user));
        Toast::success('Deployment cancelled.');

        return back();
    }
}
