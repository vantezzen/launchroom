<?php

declare(strict_types=1);

use App\Actions\Instance\IssueSignInLink;
use App\Data\Audit\AuditActor;
use App\Enums\ApiAbility;
use App\Enums\ApiTokenClient;
use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\AddressProvenNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\TeamInvitationNotification;
use App\Services\OAuth\AuthorizationCodes;
use App\Support\Auth\SignInNotice;
use App\Support\OAuth\AuthorizationGrant;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Passkeys\Passkey;
use Tests\Support\Api;

beforeEach(function (): void {
    Notification::fake();
    config(['mail.default' => 'smtp']);
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
});

/**
 * Invites an address and returns both tokens.
 *
 * @return array{mailed: ?string, copied: string}
 */
function inviteWithBothTokens(object $test, User $inviter, string $email): array
{
    $mailed = null;
    $test->actingAs($inviter)
        ->post(route('team.invitations.store'), ['email' => $email, 'role' => 'developer'])
        ->assertSessionHasNoErrors();
    $copied = basename((string) session('inertia.flash_data.invitationLinks')['links'][0]['url']);

    foreach (Notification::sentNotifications() as $notifiables) {
        foreach ($notifiables as $byType) {
            foreach ($byType[TeamInvitationNotification::class] ?? [] as $sent) {
                if (($sent['notifiable']->routes['mail'] ?? null) === $email) {
                    $mailed = basename((string) $sent['notification']->toMail($sent['notifiable'])->actionUrl);
                }
            }
        }
    }

    signOutHere();

    return ['mailed' => $mailed, 'copied' => $copied];
}

/**
 * Drops the signed-in state of this test's browser without touching the account.
 */
function signOutHere(): void
{
    auth()->shouldUse('web');
    auth()->forgetGuards();
    session()->flush();
}

function acceptAsNewPerson(object $test, string $token): User
{
    $test->post(route('invitations.accept', $token), ['name' => 'Someone', 'password' => 'copied-link-Password-1', 'password_confirmation' => 'copied-link-Password-1'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    return User::query()->latest('id')->firstOrFail();
}

/**
 * Everything someone can set up to come back to an account.
 */
function setUpWaysBackIn(User $user, Team $team): string
{
    Passkey::query()->forceCreate(['user_id' => $user->id, 'name' => 'Laptop', 'credential_id' => 'cred-'.$user->id, 'credential' => [], 'rp_id' => 'example.com']);
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
    $personal = Api::token($user, $team);

    foreach ([ApiTokenClient::Cli, ApiTokenClient::Mcp] as $client) {
        Api::token($user, $team);
        ApiToken::query()->ownedBy($user)->latest('id')->firstOrFail()->forceFill(['client' => $client])->save();
    }

    return $personal;
}

function resetPassword(object $test, User $user): void
{
    signOutHere();
    $test->post(route('password.update'), [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'the-real-Person-1',
        'password_confirmation' => 'the-real-Person-1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
}

test('an account an inviter made with the copied link is worth nothing after the real person resets the password', function (): void {
    // The admin opens the copied link themselves and prepares ways back in.
    $account = acceptAsNewPerson($this, inviteWithBothTokens($this, $this->admin, 'victim@example.com')['copied']);
    expect($account->hasVerifiedEmail())->toBeFalse()
        ->and($account->email_vouched_at)->not->toBeNull();

    $token = setUpWaysBackIn($account, $this->team);
    Api::get('/me', $token)->assertOk();
    $code = resolve(AuthorizationCodes::class)->issue(new AuthorizationGrant('client', 'App', 'http://127.0.0.1/cb', 'challenge', $account->id, $account->session_epoch, $this->team->id, [ApiAbility::cases()[0]], false, 30, null, null));
    $epoch = $account->refresh()->session_epoch;

    // It can't be used to get into another team, with either link.
    $other = Team::factory()->create();
    $otherAdmin = memberOf($other, TeamRole::Admin);
    $links = inviteWithBothTokens($this, $otherAdmin, 'victim@example.com');

    foreach ($links as $link) {
        $this->actingAs($account)->post(route('invitations.accept', (string) $link))->assertSessionHasErrors('token');
    }

    expect($account->belongsToTeam($other))->toBeFalse();

    resetPassword($this, $account);
    $notice = session(SignInNotice::KEY);
    $account->refresh();

    expect($account->hasVerifiedEmail())->toBeTrue()
        ->and($account->email_vouched_at)->toBeNull()
        ->and($account->two_factor_secret)->toBeNull()
        ->and($account->two_factor_recovery_codes)->toBeNull()
        ->and($account->two_factor_confirmed_at)->toBeNull()
        ->and($account->session_epoch)->toBeGreaterThan($epoch)
        ->and(Passkey::query()->where('user_id', $account->id)->count())->toBe(0)
        ->and(ApiToken::query()->ownedBy($account)->count())->toBe(0)
        ->and($notice)->toContain('1 passkey', 'two-factor sign-in', '3 tokens')
        ->and(resolve(AuthorizationCodes::class)->redeem($code)?->sessionEpoch)->not->toBe($account->session_epoch)
        ->and(AuditEvent::query()->where('action', AuditAction::AccountAddressProven->value)->sole()->meta)->toEqual(['passkeys' => 1, 'tokens' => 3, 'two_factor' => true]);

    signOutHere();
    Api::get('/me', $token)->assertUnauthorized();
    Notification::assertSentTo($account, AddressProvenNotification::class, fn (AddressProvenNotification $mail): bool => str_contains(implode(' ', $mail->toMail($account)->introLines), '1 passkey'));

    // The prepared password is gone too; the real person joins the other team.
    signOutHere();
    $this->post(route('login.store'), ['email' => 'victim@example.com', 'password' => 'copied-link-Password-1'])->assertSessionHasErrors('email');
    signOutHere();
    $this->post(route('login.store'), ['email' => $account->email, 'password' => 'the-real-Person-1'])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $this->post(route('invitations.accept', (string) $links['mailed']))->assertRedirect(route('dashboard'));
    expect($account->fresh()?->belongsToTeam($other))->toBeTrue();
});

test('the browser session of whoever made the account ends with the reset', function (): void {
    $account = acceptAsNewPerson($this, inviteWithBothTokens($this, $this->admin, 'victim@example.com')['copied']);
    $this->get(route('security.edit'))->assertOk();
    $session = session()->all();

    resetPassword($this, $account);
    signOutHere();

    $this->withSession($session)->get(route('security.edit'))->assertRedirect(route('login'));
});

test('the mailed link proves the address', function (): void {
    $account = acceptAsNewPerson($this, (string) inviteWithBothTokens($this, $this->admin, 'new@example.com')['mailed']);

    expect($account->hasVerifiedEmail())->toBeTrue()
        ->and($account->email_vouched_at)->toBeNull();
});

test('accepting with one link uses up the other', function (): void {
    $links = inviteWithBothTokens($this, $this->admin, 'new@example.com');
    acceptAsNewPerson($this, $links['copied']);
    signOutHere();

    $this->post(route('invitations.accept', (string) $links['mailed']), ['name' => 'X', 'password' => 'another-Password-1', 'password_confirmation' => 'another-Password-1'])
        ->assertSessionHasErrors('token');
    expect(TeamInvitation::query()->sole()->accepted_at)->not->toBeNull();
});

test('an invitation from before the copied links still proves the address', function (): void {
    $token = 'lr_inv_'.str_repeat('a', 43);
    TeamInvitation::query()->create(['team_id' => $this->team->id, 'email' => 'old@example.com', 'role' => TeamRole::Viewer, 'token_hash' => hash('sha256', $token), 'invited_by' => $this->admin->id, 'expires_at' => now()->addDay()]);

    expect(acceptAsNewPerson($this, $token)->hasVerifiedEmail())->toBeTrue();
});

test('without email a copied link works in the inviting team, and a link from the server proves the address', function (): void {
    config(['mail.default' => 'array']);
    $links = inviteWithBothTokens($this, $this->admin, 'new@example.com');
    expect($links['mailed'])->toBeNull();
    $account = acceptAsNewPerson($this, $links['copied']);

    $this->get(route('security.edit'))->assertOk();
    $this->get(route('security.edit'))->assertOk();

    $other = Team::factory()->create();
    $second = inviteWithBothTokens($this, memberOf($other, TeamRole::Admin), 'new@example.com')['copied'];
    $this->actingAs($account)->get(route('invitations.show', $second))
        ->assertInertia(fn ($page) => $page->where('mustConfirmAddress', true)->where('mailConfigured', false));
    $this->actingAs($account)->post(route('address-proof.store'))->assertSessionHasErrors('email');
    $this->actingAs($account)->post(route('invitations.accept', $second))->assertSessionHasErrors('token');

    // ./launchroom reset-password EMAIL: printing the link proves nothing yet.
    $url = resolve(IssueSignInLink::class)->handle('new@example.com', AuditActor::system());
    expect($account->refresh()->hasVerifiedEmail())->toBeFalse();
    signOutHere();
    $this->post(route('password.update'), [
        'token' => basename((string) parse_url((string) $url, PHP_URL_PATH)),
        'email' => 'new@example.com',
        'password' => 'the-real-Person-1',
        'password_confirmation' => 'the-real-Person-1',
    ])->assertSessionHasNoErrors();

    expect($account->refresh()->hasVerifiedEmail())->toBeTrue();
    signOutHere();
    $this->post(route('login.store'), ['email' => $account->email, 'password' => 'the-real-Person-1'])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $this->post(route('invitations.accept', $second))->assertRedirect(route('dashboard'));
    expect($account->fresh()?->belongsToTeam($other))->toBeTrue();
});

test('a reset with a proven address only changes the password', function (): void {
    $user = memberOf($this->team, TeamRole::Developer);
    $token = setUpWaysBackIn($user, $this->team);

    resetPassword($this, $user);

    expect($user->refresh()->two_factor_secret)->not->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(ApiToken::query()->ownedBy($user)->count())->toBe(3)
        ->and(session(SignInNotice::KEY))->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::AccountAddressProven->value)->count())->toBe(0);
    signOutHere();
    Api::get('/me', $token)->assertOk();
    Notification::assertNotSentTo($user, AddressProvenNotification::class);
});

test('a vouched account gets a reset link, never a verification link', function (): void {
    $account = acceptAsNewPerson($this, inviteWithBothTokens($this, $this->admin, 'new@example.com')['copied']);

    $this->actingAs($account)->post(route('verification.send'));
    Notification::assertNotSentTo($account, VerifyEmail::class);
    Notification::assertSentTo($account, ResetPasswordNotification::class);

    // Changing the address would prove a new one and keep what was set up.
    $this->actingAs($account)->patch(route('profile.update'), ['name' => 'Someone', 'email' => 'mine@example.com', 'current_password' => 'copied-link-Password-1'])
        ->assertSessionHasErrors('email');
    expect($account->refresh()->pending_email)->toBeNull();
});

test('confirming the address mails a reset link to the account and signs out', function (): void {
    $account = acceptAsNewPerson($this, inviteWithBothTokens($this, $this->admin, 'new@example.com')['copied']);

    $this->actingAs($account)->post(route('address-proof.store'))->assertRedirect(route('login'))->assertSessionHas(SignInNotice::KEY);
    $this->assertGuest();
    Notification::assertSentTo($account, ResetPasswordNotification::class);

    // With a proven address there is nothing to do.
    $this->actingAs($this->admin)->post(route('address-proof.store'))->assertRedirect(route('profile.edit'));
    Notification::assertNotSentTo($this->admin, ResetPasswordNotification::class);
});
