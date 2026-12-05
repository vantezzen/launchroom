<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Domains\SetEnvironmentProtection;
use App\Data\Domains\EnvironmentProtectionData;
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
 * Project settings → Environments: "Only team members" for an
 * environment's domains, with the paths that skip the sign-in (D128).
 */
final class EnvironmentProtectionController extends Controller
{
    public function update(Request $request, Project $project, Environment $environment, EnvironmentProtectionData $data, #[CurrentUser] User $user, SetEnvironmentProtection $setProtection): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('update', $environment);

        $protection = $setProtection->handle($environment, $data->enabled, $data->exceptions, $this->auditActor($request, $user));

        Toast::success($protection->enabled
            ? "Only team members can open {$environment->name} now. Visitors are asked to sign in."
            : "Anyone with the address can open {$environment->name} again.");

        return back();
    }
}
