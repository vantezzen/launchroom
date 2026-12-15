<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Account\ConfirmEmailChange;
use App\Actions\Account\UpdateProfile;
use App\Actions\Teams\DeleteAccount;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Http\Toast;
use App\Models\User;
use App\Support\Auth\OutgoingMail;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

final class ProfileController extends Controller
{
    public function edit(Request $request, #[CurrentUser] User $user): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => Features::enabled(Features::emailVerification()),
            'status' => $request->session()->get('status'),
            // A new address waits here until its link is opened (docs/09 R10).
            'pendingEmail' => $user->pending_email,
            'mailConfigured' => OutgoingMail::configured(),
        ]);
    }

    public function update(ProfileUpdateRequest $request, #[CurrentUser] User $user, UpdateProfile $update): RedirectResponse
    {
        $previousPending = $user->pending_email;
        $update->handle($user, $request->safe()->string('name')->toString(), $request->safe()->string('email')->toString(), $this->auditActor($request, $user));

        Toast::success(match (true) {
            $user->pending_email !== null => __('Check :email for a link to confirm the new address.', ['email' => $user->pending_email]),
            $previousPending !== null => __('Kept your current e-mail address.'),
            default => __('Profile updated.'),
        });

        return to_route('profile.edit');
    }

    /**
     * The signed link from the confirmation mail: only for the account it
     * was sent for, while signed in as it.
     */
    public function confirmEmail(Request $request, string $id, string $hash, #[CurrentUser] User $user, ConfirmEmailChange $confirm): RedirectResponse
    {
        abort_unless((int) $id === $user->id, 403);

        try {
            $confirm->handle($user, $hash, $this->auditActor($request, $user));
        } catch (DomainRuleViolation $e) {
            Toast::error($e->getMessage());

            return to_route('profile.edit');
        }

        Toast::success(__('Your e-mail address is changed.'));

        return to_route('profile.edit');
    }

    public function destroy(ProfileDeleteRequest $request, #[CurrentUser] User $user, DeleteAccount $deleteAccount): RedirectResponse
    {
        // Refuses for the last owner of a team or the only instance owner (review L2).
        $deleteAccount->handle($user);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
