<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\OutgoingMail;
use App\Support\Auth\SignInNotice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;

/**
 * Confirms the address of an account made through a copied invitation link:
 * mails a password reset link and signs out, because the reset page is for
 * guests. Only a new password will do, since whoever passed the link on
 * could know the old one (docs/09 R10).
 */
final class AddressProofController extends Controller
{
    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if ($user->hasVerifiedEmail()) {
            return to_route('profile.edit');
        }

        if (! OutgoingMail::configured()) {
            throw DomainRuleViolation::on('email', 'Email isn’t set up on this launchroom, so no link can be sent.');
        }

        if (Password::sendResetLink(['email' => $user->email]) === Password::RESET_THROTTLED) {
            throw DomainRuleViolation::on('email', 'A link was sent a moment ago. Check your inbox or try again in a minute.');
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with(SignInNotice::KEY, "Open the link we sent to {$user->email} and choose a new password. That confirms your address.");
    }
}
