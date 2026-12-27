<?php

declare(strict_types=1);

namespace App\Http\Controllers\Buckets;

use App\Actions\Buckets\CancelStorageMove;
use App\Actions\Buckets\MoveStorageHere;
use App\Actions\Buckets\RetryStorageCopy;
use App\Actions\Buckets\UpdateExternalStorage;
use App\Actions\Buckets\UseExternalStorage;
use App\Data\Buckets\ExternalStorageInput;
use App\Data\Buckets\MoveStorageHereInput;
use App\Data\Buckets\UpdateExternalStorageInput;
use App\Enums\Buckets\BucketBackingStatus;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Buckets\BucketBacking;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Settings → Source → "Storage location" of a Bucket service (D150):
 * keep the files at a provider in this environment, bring them back,
 * change the keys or the previews choice, and retry or stop a copy.
 */
final class BucketStorageController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, Service $service, ExternalStorageInput $input, #[CurrentUser] User $user, UseExternalStorage $use): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageStorage', $instance);

        $backing = $use->handle($instance, $input, $user, $this->auditActor($request, $user));

        Toast::success($backing->status === BucketBackingStatus::Copying
            ? "Copying the files to {$backing->provider->label()}. Apps switch once the copy is done."
            : "Files are stored at {$backing->provider->label()} with the next deploy.");

        return back();
    }

    public function update(Request $request, Project $project, Environment $environment, Service $service, UpdateExternalStorageInput $input, #[CurrentUser] User $user, UpdateExternalStorage $update): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageStorage', $instance);

        $update->handle($instance, $input, $user, $this->auditActor($request, $user));

        Toast::success($input->accessKeyId !== null && $input->accessKeyId !== '' ? 'Keys checked and saved. Apps get them with the next deploy.' : 'Saved.');

        return back();
    }

    public function destroy(Request $request, Project $project, Environment $environment, Service $service, MoveStorageHereInput $input, #[CurrentUser] User $user, MoveStorageHere $move): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageStorage', $instance);

        $backing = $move->handle($instance, $input, $user, $this->auditActor($request, $user));

        Toast::success($backing instanceof BucketBacking
            ? 'Deploy to start the bucket on this server. The files are copied back once it runs.'
            : 'Files are stored on this server with the next deploy.');

        return back();
    }

    public function retry(Project $project, Environment $environment, Service $service, RetryStorageCopy $retry): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageStorage', $instance);

        $retry->handle($instance);

        Toast::info('Copying again. Files already there are skipped.');

        return back();
    }

    public function cancel(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, CancelStorageMove $cancel): RedirectResponse
    {
        $instance = RouteScope::editable(RouteScope::instance($project, $environment, $service));
        Gate::authorize('manageStorage', $instance);

        $cancel->handle($instance, $this->auditActor($request, $user));

        Toast::success('Move stopped. Nothing was deleted.');

        return back();
    }
}
