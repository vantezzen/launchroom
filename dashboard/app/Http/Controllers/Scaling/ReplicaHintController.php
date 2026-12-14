<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scaling;

use App\Actions\Scaling\AddSuggestedReplica;
use App\Actions\Scaling\DismissReplicaHint;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The CPU-bound insight's two buttons (D153, docs/15 §2.5): Add a replica
 * stages replicas + 1 (the settings permission, like Settings → Scaling;
 * applying needs deploy as always) and Dismiss hides it for 30 days.
 */
final class ReplicaHintController extends Controller
{
    public function stage(Project $project, Environment $environment, Service $service, AddSuggestedReplica $add): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);
        $instance = $add->handle($instance);

        Toast::success("{$service->name} gets {$instance->scaling->replicas} replicas when you apply.");

        return back();
    }

    public function dismiss(Project $project, Environment $environment, Service $service, DismissReplicaHint $dismiss): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);
        $dismiss->handle($instance);

        return back();
    }
}
