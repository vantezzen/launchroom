<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\SitePreviews\UpdateSitePreviewsSetting;
use App\Data\SitePreviews\SitePreviewsSettingInput;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Queries\ControlPlaneHealth;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → System (G41), instance owners only: the control plane's
 * services as the main server's watchdog sees them, background jobs,
 * the scheduler, storage, the control-plane backup and versions, with the
 * same checks `./launchroom doctor` runs. Read-only; Horizon is linked for
 * the jobs' details. Also the instance switch for site previews (D166).
 */
final class SystemController extends Controller
{
    public function show(#[CurrentUser] User $user, ControlPlaneHealth $health): Response
    {
        Gate::authorize('manageInstance');

        return Inertia::render('settings/system', [
            'system' => $health->page(Gate::forUser($user)->allows('viewHorizon')),
            'sitePreviews' => InstanceSettings::current()->site_previews,
        ]);
    }

    /**
     * Site previews on or off (D166).
     */
    public function updateSitePreviews(Request $request, #[CurrentUser] User $user, SitePreviewsSettingInput $input, UpdateSitePreviewsSetting $update): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $settings = $update->handle($input->enabled, $this->auditActor($request, $user));
        Toast::success($settings->site_previews ? 'Site previews are on.' : 'Site previews are off.');

        return back();
    }
}
