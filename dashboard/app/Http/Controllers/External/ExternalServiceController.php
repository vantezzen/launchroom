<?php

declare(strict_types=1);

namespace App\Http\Controllers\External;

use App\Actions\External\CheckExternalService;
use App\Actions\External\SaveExternalValues;
use App\Actions\External\UpdateExternalPreviews;
use App\Data\External\ExternalPreviewsInput;
use App\Data\External\ExternalValuesInput;
use App\Enums\External\ExternalCheckState;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Settings → Connection of an external service (D159): its values in this
 * environment, "Check again" and which values previews get.
 */
final class ExternalServiceController extends Controller
{
    public function update(Request $request, Project $project, Environment $environment, Service $service, ExternalValuesInput $input, #[CurrentUser] User $user, SaveExternalValues $save): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageExternal', $instance);

        $check = $save->handle($instance, $input->clean(), $user, $this->auditActor($request, $user));

        match ($check->state) {
            ExternalCheckState::Failed => Toast::warning("Saved. {$check->message}"),
            default => Toast::success('Saved. Apps get the values with their next deploy.'),
        };

        return back();
    }

    public function check(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, CheckExternalService $check): RedirectResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('manageExternal', $instance);

        $result = $check->handle($instance, $user, $this->auditActor($request, $user));

        $result->state === ExternalCheckState::Failed ? Toast::warning($result->message) : Toast::success($result->message);

        return back();
    }

    public function previews(Request $request, Project $project, Environment $environment, Service $service, ExternalPreviewsInput $input, #[CurrentUser] User $user, UpdateExternalPreviews $update): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageExternal', $instance);

        $update->handle($service, $input->previews, $user, $this->auditActor($request, $user));

        Toast::success('Saved. Previews get these values with their next deploy.');

        return back();
    }
}
