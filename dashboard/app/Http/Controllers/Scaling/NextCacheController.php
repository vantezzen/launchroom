<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scaling;

use App\Actions\Scaling\AddNextCache;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Add a shared cache" on Settings → Scaling (D155): for a Next.js app that
 * already ran more than one replica before launchroom added caches on its
 * own. Stages the same node and connection as a scale-up does.
 */
final class NextCacheController extends Controller
{
    public function stage(Request $request, Project $project, Environment $environment, Service $service, AddNextCache $add): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);
        $user = $request->user();
        $cache = $add->handle($instance, $user instanceof User ? $user : null);

        if (! $cache instanceof Service) {
            Toast::error('This app doesn’t need a shared cache: it runs one replica, or it isn’t a Next.js app built by launchroom.');
        } else {
            Toast::success("{$cache->name} is added when you apply.");
        }

        return back();
    }
}
