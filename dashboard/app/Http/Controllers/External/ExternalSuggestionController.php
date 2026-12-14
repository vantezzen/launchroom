<?php

declare(strict_types=1);

namespace App\Http\Controllers\External;

use App\Actions\External\DismissExternalSuggestion;
use App\Actions\External\MoveVariablesToExternalService;
use App\Data\External\ExternalSuggestionInput;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Found 3 outside services in your variables" on the canvas (D162): put
 * one on the canvas (one staged change: the node, its connections, the
 * apps' variables as references) or dismiss it.
 */
final class ExternalSuggestionController extends Controller
{
    public function move(Request $request, Project $project, Environment $environment, ExternalSuggestionInput $input, #[CurrentUser] User $user, MoveVariablesToExternalService $move): RedirectResponse
    {
        Gate::authorize('moveExternal', $project);
        RouteScope::environment($project, $environment);

        $node = $move->handle($project, $input->suggestion, $user, $this->auditActor($request, $user));

        Toast::success("{$node->name} is on the canvas. It goes live when you apply.");

        return back();
    }

    public function dismiss(Project $project, Environment $environment, ExternalSuggestionInput $input, DismissExternalSuggestion $dismiss): RedirectResponse
    {
        Gate::authorize('moveExternal', $project);
        RouteScope::environment($project, $environment);

        $dismiss->handle($project, $input->suggestion);

        return back();
    }
}
