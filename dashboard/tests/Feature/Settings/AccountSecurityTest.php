<?php

declare(strict_types=1);

use App\Actions\Instance\IssueSignInLink;
use App\Actions\Instance\ResetOwnerTwoFactor;
use App\Data\Audit\AuditActor;
use App\Enums\AuditAction;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Responses\UniformPasswordResetLinkResponse;
use App\Models\AuditEvent;
use App\Models\User;
use App\Notifications\AccountSecurityChangedNotification;
use App\Notifications\ConfirmEmailChangeNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;

/*
 * Account e-mail and session hardening (docs/09 R10): one form of every
 * address, e-mail changes that wait for the new address, sessions that end
 * after a credential change elsewhere, and the auth throttles.
 */

beforeEach(fn () => Notification::fake());

/**
 * A second session of $user, signed in under its epoch at that time.
 */
function otherSessionOf(object $test, User $user, int $epoch): object
{
    return $test->withSession([EnsureSessionIsCurrent::EPOCH => $user->id.':'.$epoch])->actingAs($user);
}

test('e-mail addresses are stored trimmed and lowercase, and unique case-insensitively (AUTHN-1)', function (): void {
    $user = User::factory()->create(['email' => '  Owner@Example.COM ']);
    $other = User::factory()->create(['email' => 'taken@example.com']);

    expect($user->refresh()->email)->toBe('owner@example.com')
        ->and(User::query()->withEmail('OWNER@example.com')->sole()->id)->toBe($user->id);

    config(['mail.default' => 'smtp']);
    $this->actingAs($user)->from(route('profile.edit'))
        ->patch(route('profile.update'), ['name' => $user->name, 'email' => 'TAKEN@example.com', 'current_password' => 'password'])
        ->assertSessionHasErrors('email');

    expect($user->refresh()->pending_email)->toBeNull()
        ->and($other->refresh()->email)->toBe('taken@example.com');
});

test('a case-only edit needs no password and keeps password sign-in and the recovery commands working (AUTHN-1)', function (): void {
    $user = User::factory()->instanceOwner()->create(['email' => 'owner@example.com']);

    $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'Owner@Example.com'])
        ->assertSessionHasNoErrors();
    expect($user->refresh()->email)->toBe('owner@example.com');

    auth()->logout();
    $this->post(route('login.store'), ['email' => 'OWNER@example.com', 'password' => 'password'])->assertSessionHasNoErrors();

    expect(resolve(IssueSignInLink::class)->handle('Owner@Example.com', AuditActor::system()))->toContain('email=owner%40example.com')
        ->and(resolve(ResetOwnerTwoFactor::class)->handle(' OWNER@example.com', AuditActor::system())->id)->toBe($user->id);
});

test('without working mail an e-mail change is refused instead of locking the account out (AUTHN-2)', function (): void {
    config(['mail.default' => 'array']);
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertInertia(fn ($page) => $page->where('mailConfigured', false)->where('pendingEmail', null));

    $this->actingAs($user)->from(route('profile.edit'))
        ->patch(route('profile.update'), ['name' => $user->name, 'email' => 'new@example.com', 'current_password' => 'password'])
        ->assertSessionHasErrors('email');

    expect($user->refresh()->email)->toBe('old@example.com')
        ->and($user->pending_email)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue();
    $this->actingAs($user)->get(route('security.edit'))->assertOk();
});

test('the confirmation link works only for its account, its pending address and while the address is free (AUTHZ-1)', function (): void {
    config(['mail.default' => 'smtp']);
    $user = User::factory()->create(['email' => 'old@example.com']);
    $mallory = User::factory()->create();

    $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'new@example.com', 'current_password' => 'password']);
    $url = null;
    Notification::assertSentOnDemand(ConfirmEmailChangeNotification::class, function (ConfirmEmailChangeNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$url): bool {
        $url = $notification->url;

        return true;
    });

    // Someone else's session can't use it, and a tampered link isn't signed.
    $this->actingAs($mallory)->get((string) $url)->assertForbidden();
    $this->actingAs($user)->get(str_replace('signature=', 'signature=0', (string) $url))->assertForbidden();

    // Another account took the address in the meantime.
    User::factory()->create(['email' => 'new@example.com']);
    $this->actingAs($user)->get((string) $url)->assertRedirect(route('profile.edit'));
    expect($user->refresh()->email)->toBe('old@example.com');

    // A link for an address that is no longer pending is void.
    $stale = URL::temporarySignedRoute('profile.email.confirm', now()->addHour(), ['id' => $user->id, 'hash' => hash('sha256', 'other@example.com')]);
    $this->actingAs($user)->get($stale)->assertRedirect(route('profile.edit'));
    expect($user->refresh()->email)->toBe('old@example.com');
});

test('entering the current address again drops a pending change', function (): void {
    config(['mail.default' => 'smtp']);
    $user = User::factory()->create(['email' => 'old@example.com', 'pending_email' => 'new@example.com']);

    $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'old@example.com'])->assertSessionHasNoErrors();

    expect($user->refresh()->pending_email)->toBeNull();
});

test('a confirmed e-mail change signs out every other session (AUTHZ-1)', function (): void {
    config(['mail.default' => 'smtp']);
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'new@example.com', 'current_password' => 'password']);
    $url = URL::temporarySignedRoute('profile.email.confirm', now()->addHour(), ['id' => $user->id, 'hash' => hash('sha256', 'new@example.com')]);
    $this->actingAs($user)->get($url)->assertRedirect(route('profile.edit'));

    expect($user->refresh()->session_epoch)->toBe(1);
    // This session stays signed in.
    $this->actingAs($user)->get(route('profile.edit'))->assertOk();

    // A session from before is signed out.
    $this->flushSession();
    otherSessionOf($this, $user->fresh(), 0)->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('a password change keeps this session and signs out the others (AUTHN-3)', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))
        ->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-new-Passw0rd-long', 'password_confirmation' => 'a-new-Passw0rd-long'])
        ->assertSessionHasNoErrors();

    expect($user->session_epoch)->toBe(1)
        ->and(session(EnsureSessionIsCurrent::EPOCH))->toBe($user->id.':1');
    $this->actingAs($user)->get(route('security.edit'))->assertOk();
    Notification::assertSentTo($user, AccountSecurityChangedNotification::class);

    $this->flushSession();
    otherSessionOf($this, $user->fresh(), 0)->get(route('security.edit'))->assertRedirect(route('login'));
});

test('a session from before epoch stamps existed is signed out once the credentials changed', function (): void {
    $user = User::factory()->create();

    // Unchanged credentials: let through and stamped.
    $this->actingAs($user)->get(route('security.edit'))->assertOk();
    expect(session(EnsureSessionIsCurrent::EPOCH))->toBe($user->id.':0');

    $this->flushSession();
    $user->endOtherSessions();

    // No stamp after a change: it can't just pick up the new epoch.
    $this->actingAs($user->fresh())->get(route('security.edit'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('a password reset, two-factor and passkey changes are audited, mailed and end other sessions (AUTHN-3)', function (object $event, AuditAction $action): void {
    $user = User::factory()->create();
    $user->refresh();

    event($event($user));

    expect($user->refresh()->session_epoch)->toBe(1)
        ->and(AuditEvent::query()->where('action', $action->value)->where('subject_id', (string) $user->id)->exists())->toBeTrue();
    Notification::assertSentTo($user, AccountSecurityChangedNotification::class);
})->with([
    'password reset' => [fn (): Closure => fn (User $user): PasswordReset => new PasswordReset($user), AuditAction::AccountPasswordReset],
    'two-factor on' => [fn (): Closure => fn (User $user): TwoFactorAuthenticationConfirmed => new TwoFactorAuthenticationConfirmed($user), AuditAction::AccountTwoFactorEnabled],
    'two-factor off' => [fn (): Closure => fn (User $user): TwoFactorAuthenticationDisabled => new TwoFactorAuthenticationDisabled($user), AuditAction::AccountTwoFactorDisabled],
    'recovery codes' => [fn (): Closure => fn (User $user): RecoveryCodesGenerated => new RecoveryCodesGenerated($user), AuditAction::AccountRecoveryCodesRegenerated],
    'passkey added' => [fn (): Closure => fn (User $user): PasskeyRegistered => new PasskeyRegistered($user, new Passkey), AuditAction::AccountPasskeyAdded],
    'passkey removed' => [fn (): Closure => fn (User $user): PasskeyDeleted => new PasskeyDeleted($user, new Passkey), AuditAction::AccountPasskeyRemoved],
]);

test('the recovery commands sign out every session; printing a sign-in link doesn’t prove the address (AUTHN-2, AUTHN-3)', function (): void {
    $user = User::factory()->unverified()->instanceOwner()->create(['email' => 'owner@example.com']);

    resolve(IssueSignInLink::class)->handle('owner@example.com', AuditActor::system());
    expect($user->refresh()->session_epoch)->toBe(1)
        ->and($user->hasVerifiedEmail())->toBeFalse();

    resolve(ResetOwnerTwoFactor::class)->handle('owner@example.com', AuditActor::system());
    expect($user->refresh()->session_epoch)->toBe(2);

    otherSessionOf($this, $user, 1)->get(route('dashboard'))->assertRedirect(route('login'));
});

test('the TOTP setup key is only readable while two-factor is being set up (AUTHN-3)', function (): void {
    $user = User::factory()->create(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['a'])), 'two_factor_confirmed_at' => null]);

    $this->actingAs($user)->getJson(route('two-factor.secret-key'))->assertOk();

    $user->forceFill(['two_factor_confirmed_at' => now()])->save();
    $this->actingAs($user)->getJson(route('two-factor.secret-key'))->assertForbidden();
    $this->actingAs($user)->getJson(route('two-factor.qr-code'))->assertForbidden();
});

test('confirmed two-factor can’t be set up again on top, which would replace the secret without any event', function (): void {
    $user = User::factory()->withTwoFactor()->create();
    $secret = $user->two_factor_secret;

    $this->actingAs($user)->postJson(route('two-factor.enable'), ['force' => true])->assertStatus(409);

    expect($user->refresh()->two_factor_secret)->toBe($secret);
});

test('recovery codes need a recent sign-in or a fresh two-factor setup (AUTHN-3)', function (): void {
    $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => now()->subHour()]);

    $this->actingAs($user)->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
    $this->actingAs($user)->postJson(route('two-factor.regenerate-recovery-codes'))->assertStatus(423);

    $this->withSession([EnsureSessionIsCurrent::SIGNED_IN_AT => now()->subMinutes(5)->getTimestamp()])
        ->actingAs($user)->getJson(route('two-factor.recovery-codes'))->assertOk();

    $this->flushSession();
    $user->forceFill(['two_factor_confirmed_at' => now()->subMinutes(2)])->save();
    $this->actingAs($user)->getJson(route('two-factor.recovery-codes'))->assertOk();
});

test('signing in with a password marks the session as freshly signed in', function (): void {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();

    expect(session(EnsureSessionIsCurrent::SIGNED_IN_AT))->toBeInt()
        ->and(session(EnsureSessionIsCurrent::EPOCH))->toBe($user->id.':0');
});

test('profile updates and account deletion are throttled, so a stolen session gets no password oracle (AUTHN-5)', function (string $method): void {
    $user = User::factory()->create();

    foreach (range(1, 6) as $_) {
        $this->actingAs($user)->from(route('profile.edit'))->{$method}(route($method === 'patch' ? 'profile.update' : 'profile.destroy'), ['name' => $user->name, 'email' => 'x@example.com', 'current_password' => 'wrong', 'password' => 'wrong']);
    }

    $this->actingAs($user)->{$method}(route($method === 'patch' ? 'profile.update' : 'profile.destroy'), ['name' => $user->name, 'email' => 'x@example.com', 'current_password' => 'wrong', 'password' => 'wrong'])
        ->assertStatus(429);
})->with(['patch', 'delete']);

test('forgot-password answers the same for unknown addresses and is throttled per IP (AUTHN-7)', function (): void {
    User::factory()->create(['email' => 'known@example.com']);

    $this->from(route('password.request'))->post(route('password.email'), ['email' => 'known@example.com'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', UniformPasswordResetLinkResponse::MESSAGE);
    $this->from(route('password.request'))->post(route('password.email'), ['email' => 'nobody@example.com'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', UniformPasswordResetLinkResponse::MESSAGE);
    // The broker's per-account throttle answers the same too.
    $this->from(route('password.request'))->post(route('password.email'), ['email' => 'known@example.com'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', UniformPasswordResetLinkResponse::MESSAGE);

    foreach (range(1, 2) as $i) {
        $this->post(route('password.email'), ['email' => "someone{$i}@example.com"]);
    }

    $this->from(route('password.request'))->post(route('password.email'), ['email' => 'last@example.com'])
        ->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Too many attempts');
});
