<?php

declare(strict_types=1);

namespace App\Http\Controllers\Buckets;

use App\Actions\Buckets\ApproveBucketCopyDeletes;
use App\Actions\Buckets\KeepBucketCopy;
use App\Actions\Buckets\StopBucketCopy;
use App\Actions\Buckets\UseBucketCopy;
use App\Data\Buckets\KeepBucketCopyInput;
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
 * Settings → Source → "Copy on another server" of a Bucket service (D160):
 * keep a standby copy, stop keeping it, confirm deletions its guard held
 * back, and switch to it while the bucket's server is offline.
 */
final class BucketCopyController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, Service $service, KeepBucketCopyInput $input, #[CurrentUser] User $user, KeepBucketCopy $keep): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);

        $standby = $keep->handle($instance, $input->server, $user, $this->auditActor($request, $user));
        $standby->loadMissing('server');

        Toast::success("Copying the files to {$standby->server->name}. They stay in sync every minute from then on.");

        return back();
    }

    public function destroy(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, StopBucketCopy $stop): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);

        $stop->handle($instance, $this->auditActor($request, $user));

        Toast::success('The copy is no longer kept in sync.');

        return back();
    }

    public function approveDeletes(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, ApproveBucketCopyDeletes $approve): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);

        $count = $approve->handle($instance, $this->auditActor($request, $user));

        Toast::success(number_format($count).' files are deleted on the copy with the next sync.');

        return back();
    }

    public function failover(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, UseBucketCopy $use): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('update', $instance);

        $result = $use->handle($instance, $this->auditActor($request, $user));

        Toast::success("Apps reach the bucket on {$result->to} now. {$result->from} becomes the copy when it’s back online.");

        return back();
    }
}
