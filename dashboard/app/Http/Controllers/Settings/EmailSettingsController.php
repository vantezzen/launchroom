<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Mail\RemoveMailSettings;
use App\Actions\Mail\SaveMailSettings;
use App\Actions\Mail\SendTestEmail;
use App\Data\Mail\EnvironmentMailData;
use App\Data\Mail\MailProviderData;
use App\Data\Mail\MailSettingsData;
use App\Data\Mail\SaveMailSettingsData;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Mail\MailSettings;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Email (D175), instance owners only: how this launchroom sends
 * invitations, alerts and password resets.
 */
final class EmailSettingsController extends Controller
{
    public function edit(#[CurrentUser] User $user): Response
    {
        Gate::authorize('manageInstance');

        $settings = MailSettings::active();

        return Inertia::render('settings/email', [
            'settings' => $settings instanceof MailSettings ? MailSettingsData::fromModel($settings) : null,
            'environment' => EnvironmentMailData::current(),
            'providers' => MailProviderData::offered(),
            'testAddress' => $user->email,
        ]);
    }

    public function update(Request $request, SaveMailSettingsData $data, #[CurrentUser] User $user, SaveMailSettings $save): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $save->handle($data, $user, $this->auditActor($request, $user));

        Toast::success('Email settings saved.');

        return back();
    }

    public function destroy(Request $request, #[CurrentUser] User $user, RemoveMailSettings $remove): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $remove->handle($this->auditActor($request, $user));

        Toast::success('Email settings removed.');

        return back();
    }

    public function test(#[CurrentUser] User $user, SendTestEmail $send): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $error = $send->handle($user);

        // Shown beside the button, like a channel's test (docs/15 §3.6).
        Inertia::flash('emailTestResult', [
            'ok' => $error === null,
            'message' => $error ?? "Sent to {$user->email}. Check the spam folder if it isn’t there in a minute.",
        ]);

        return back();
    }
}
