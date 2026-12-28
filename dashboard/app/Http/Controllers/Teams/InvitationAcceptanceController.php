<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\AcceptInvitation;
use App\Actions\Teams\FindInvitation;
use App\Data\Audit\AuditActor;
use App\Data\Teams\AcceptInvitationData;
use App\Data\Teams\InvitationPreviewData;
use App\Enums\ActorType;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\Auth\OutgoingMail;
use App\Support\Auth\PasswordHint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Accepting an invitation is the only way to get an account besides the
 * first-run setup (docs/09 R10). Public routes: the token is the credential
 * (single use, expiring, bound to the e-mail), and they are rate-limited.
 */
final class InvitationAcceptanceController extends Controller
{
    public function show(Request $request, string $token, FindInvitation $findInvitation): Response|SymfonyResponse
    {
        $invitation = $findInvitation->handle($token);

        if (! $invitation instanceof TeamInvitation) {
            // Expired, already used or revoked: a page that says so and who
            // to ask (U28), not "this page doesn't exist". The token stays
            // the only key: nothing about the team is shown for it.
            return Inertia::render('invitations/show', [
                'state' => 'unusable',
                'invitedBy' => $findInvitation->handle($token, pendingOnly: false)?->inviter?->name,
            ])->toResponse($request)->setStatusCode(410);
        }

        $hasAccount = User::query()->whereRaw('lower(email) = ?', [Str::lower($invitation->email)])->exists();

        // Someone with an account signs in first and lands back here, so
        // joining is one press (U28).
        if ($hasAccount && ! $request->user() instanceof User) {
            $request->session()->put('url.intended', route('invitations.show', ['token' => $token]));
        }

        return Inertia::render('invitations/show', [
            'state' => 'open',
            'token' => $token,
            'invitation' => new InvitationPreviewData(
                $invitation->team->name,
                $invitation->email,
                $invitation->role,
                $invitation->inviter?->name,
                $hasAccount,
            ),
            'signedInAs' => $request->user()?->email,
            // An unproven address can't join through an invitation (docs/09 R10).
            'mustConfirmAddress' => $request->user() instanceof User && ! $request->user()->hasVerifiedEmail(),
            'mailConfigured' => OutgoingMail::configured(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'passwordHint' => PasswordHint::for(),
        ]);
    }

    public function store(Request $request, string $token, AcceptInvitation $acceptInvitation): RedirectResponse
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;

        $account = null;

        if (! $user instanceof User) {
            $account = AcceptInvitationData::validateAndCreate($request->all());
        }

        $member = $acceptInvitation->handle(
            $token,
            $user,
            $account,
            $user instanceof User
                ? $this->auditActor($request, $user)
                : new AuditActor(ActorType::System, null, $request->ip(), $request->userAgent()),
        );

        if (! $user instanceof User) {
            Auth::login($member);
            $request->session()->regenerate();
        }

        Toast::success('You joined the team.');

        return to_route('dashboard');
    }
}
