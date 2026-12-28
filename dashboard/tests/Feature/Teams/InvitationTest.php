<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    config(['mail.default' => 'smtp']);
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
});

/**
 * Invite through the HTTP endpoint and capture the token from the e-mail.
 */
function inviteAndCaptureToken(object $test, User $inviter, string $email, TeamRole $role): string
{
    $test->actingAs($inviter)
        ->post(route('team.invitations.store'), ['email' => $email, 'role' => $role->value])
        ->assertSessionHasNoErrors();

    $token = null;
    Notification::assertSentOnDemand(TeamInvitationNotification::class, function (TeamInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$token, $email): bool {
        $mail = $notification->toMail($notifiable);
        $token = basename((string) $mail->actionUrl);

        return $notifiable->routes['mail'] === $email;
    });

    return (string) $token;
}

test('admins invite by e-mail; the token is stored hashed and audited', function (): void {
    $token = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Developer);
    $invitation = TeamInvitation::query()->sole();

    expect($token)->toStartWith('lr_inv_')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->toArray())->not->toHaveKey('token_hash')
        ->and(AuditEvent::query()->where('action', AuditAction::MemberInvited->value)->sole()->meta)->toEqual(['email' => 'new@example.com', 'role' => 'developer']);
});

test('an inviter cannot grant a role above their own', function (): void {
    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['email' => 'boss@example.com', 'role' => 'owner'])
        ->assertSessionHasErrors('role');

    expect(TeamInvitation::query()->count())->toBe(0);
});

test('developers and viewers cannot invite', function (TeamRole $role): void {
    $member = memberOf($this->team, $role);

    $this->actingAs($member)
        ->post(route('team.invitations.store'), ['email' => 'x@example.com', 'role' => 'viewer'])
        ->assertForbidden();
})->with([[TeamRole::Developer], [TeamRole::Viewer]]);

test('a new person creates their account through the invitation (invite-only registration)', function (): void {
    $token = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Developer);
    auth()->logout();

    $this->get(route('invitations.show', $token))->assertOk();

    $this->post(route('invitations.accept', $token), [
        'name' => 'New Person',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard'));

    $user = User::query()->where('email', 'new@example.com')->sole();

    expect($user->roleIn($this->team))->toBe(TeamRole::Developer)
        ->and($user->current_team_id)->toBe($this->team->id)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(TeamInvitation::query()->sole()->accepted_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('invitations are single use', function (): void {
    $token = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);
    auth()->logout();

    $payload = ['name' => 'A', 'password' => 'password', 'password_confirmation' => 'password'];
    $this->post(route('invitations.accept', $token), $payload)->assertRedirect();
    auth()->logout();

    $this->get(route('invitations.show', $token))->assertStatus(410)
        ->assertInertia(fn ($page) => $page->where('state', 'unusable')->where('invitedBy', $this->admin->name)->missing('invitation'));
    $this->post(route('invitations.accept', $token), $payload)->assertSessionHasErrors('token');
});

test('invitations expire', function (): void {
    $token = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);
    auth()->logout();
    $this->travel(8)->days();

    // A page that says so and who to ask, never a 404 (U28).
    $this->get(route('invitations.show', $token))->assertStatus(410)
        ->assertInertia(fn ($page) => $page->component('invitations/show')->where('state', 'unusable')->where('invitedBy', $this->admin->name));
});

test('an unknown or revoked invitation names nobody', function (): void {
    inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);
    TeamInvitation::query()->delete();
    auth()->logout();

    $this->get(route('invitations.show', 'lr_inv_'.str_repeat('a', 43)))->assertStatus(410)
        ->assertInertia(fn ($page) => $page->where('state', 'unusable')->where('invitedBy', null));
});

test('someone with an account signs in and lands back on the invitation (U28)', function (): void {
    $invitee = User::factory()->create(['email' => 'member@example.com']);
    $token = inviteAndCaptureToken($this, $this->admin, 'member@example.com', TeamRole::Viewer);
    auth()->logout();

    $this->get(route('invitations.show', $token))->assertOk()
        ->assertInertia(fn ($page) => $page->where('state', 'open')->where('invitation.hasAccount', true)->where('signedInAs', null));

    $this->post(route('login.store'), ['email' => 'member@example.com', 'password' => 'password'])
        ->assertRedirect(route('invitations.show', $token));

    $this->get(route('invitations.show', $token))->assertOk()
        ->assertInertia(fn ($page) => $page->where('signedInAs', 'member@example.com'));
    $this->post(route('invitations.accept', $token))->assertRedirect(route('dashboard'));
    expect($invitee->fresh()?->roleIn($this->team))->toBe(TeamRole::Viewer);
});

test('the invitation e-mail names the team, the inviter and what the role can do (U28)', function (): void {
    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['email' => 'new@example.com', 'role' => 'developer'])
        ->assertSessionHasNoErrors();

    Notification::assertSentOnDemand(TeamInvitationNotification::class, function (TeamInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
        $mail = $notification->toMail($notifiable);
        $html = (string) $mail->render();
        $text = view($mail->view['text'], $mail->data())->render();
        $team = $this->team->name;

        expect($mail->subject)->toBe("{$this->admin->name} invited you to {$team} on launchroom")
            ->and($mail->introLines)->toContain("{$this->admin->name} invited you to join {$team} as a developer.")
            ->and($mail->introLines)->toContain('As a developer you can deploy and edit projects.')
            ->and(implode(' ', $mail->introLines))->toContain('uses launchroom to deploy its apps and databases')
            ->and($mail->actionText)->toBe("Join {$team}")
            ->and($html)->toContain(e("Join {$team}"))->not->toContain('Hello!')->not->toContain('trouble clicking')
            ->and($text)->toContain((string) $mail->actionUrl)->not->toContain('#')->not->toContain('Hello!');

        return true;
    });
});

test('an existing user accepts while signed in, only with the invited e-mail', function (): void {
    $invitee = User::factory()->create(['email' => 'member@example.com']);
    $stranger = User::factory()->create();
    $token = inviteAndCaptureToken($this, $this->admin, 'member@example.com', TeamRole::Viewer);

    $this->actingAs($stranger)->post(route('invitations.accept', $token))->assertSessionHasErrors('token');
    expect($stranger->belongsToTeam($this->team))->toBeFalse();

    $this->actingAs($invitee)->post(route('invitations.accept', $token))->assertRedirect(route('dashboard'));
    expect($invitee->fresh()?->roleIn($this->team))->toBe(TeamRole::Viewer);
});

test('guests cannot take over an existing account through an invitation', function (): void {
    User::factory()->create(['email' => 'member@example.com']);
    $token = inviteAndCaptureToken($this, $this->admin, 'member@example.com', TeamRole::Viewer);
    auth()->logout();

    $this->post(route('invitations.accept', $token), ['name' => 'X', 'password' => 'password', 'password_confirmation' => 'password'])
        ->assertSessionHasErrors('token');
    $this->assertGuest();
});

test('admins revoke invitations of their team only', function (): void {
    inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);
    $invitation = TeamInvitation::query()->sole();
    $outsider = memberOf(Team::factory()->create(), TeamRole::Owner);

    $this->actingAs($outsider)->delete(route('team.invitations.destroy', $invitation->public_id))->assertNotFound();
    $this->actingAs($this->admin)->delete(route('team.invitations.destroy', $invitation->public_id))->assertRedirect();

    expect(TeamInvitation::query()->count())->toBe(0);
});

test('a new invitation for the same e-mail replaces the previous token', function (): void {
    $first = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);
    Notification::fake();
    inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Developer);
    auth()->logout();

    $this->get(route('invitations.show', $first))->assertStatus(410);
    expect(TeamInvitation::query()->count())->toBe(1);
});

test('existing members cannot be invited again', function (): void {
    $member = memberOf($this->team, TeamRole::Viewer);

    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['email' => $member->email, 'role' => 'viewer'])
        ->assertSessionHasErrors('email');
    expect(Membership::query()->where('user_id', $member->id)->count())->toBe(1);
});

test('several people can be invited at once, members are skipped and named', function (): void {
    $member = memberOf($this->team, TeamRole::Viewer);

    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['emails' => "a@example.com, B@example.com\n{$member->email}; a@example.com", 'role' => 'developer'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(TeamInvitation::query()->pluck('email')->sort()->values()->all())->toBe(['a@example.com', 'b@example.com'])
        ->and(TeamInvitation::query()->where('role', TeamRole::Developer->value)->count())->toBe(2);
    Notification::assertSentOnDemandTimes(TeamInvitationNotification::class, 2);
});

test('the inviter sees a link once that works but isn’t the mailed one (D175)', function (): void {
    $mailed = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Developer);
    $flash = session('inertia.flash_data.invitationLinks');
    $token = basename((string) $flash['links'][0]['url']);

    expect($flash['emailed'])->toBeTrue()
        ->and($token)->toStartWith('lr_inv_')->not->toBe($mailed)
        ->and(json_encode(session()->all()))->not->toContain($mailed)
        ->and(TeamInvitation::query()->sole()->toArray())->not->toHaveKeys(['token_hash', 'link_token_hash'])
        ->and(session('inertia.flash_data.toast.message'))->toBe('Invitation sent to new@example.com.');

    $this->get(route('team.edit'))->assertOk();
    expect($this->get(route('team.edit'))->getContent())->not->toContain($token);
    auth()->logout();
    $this->get(route('invitations.show', $token))->assertOk();
});

test('without email nothing claims to be sent and the link is the way in (D175)', function (): void {
    config(['mail.default' => 'array']);

    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['emails' => 'a@example.com, b@example.com', 'role' => 'viewer'])
        ->assertSessionHasNoErrors();

    $flash = session('inertia.flash_data.invitationLinks');
    expect($flash['emailed'])->toBeFalse()
        ->and(array_column($flash['links'], 'email'))->toBe(['a@example.com', 'b@example.com'])
        ->and(session('inertia.flash_data.toast.message'))->toBe('Invited 2 people. Copy the links and send them yourself.');
    Notification::assertNothingSent();

    // "Send again" is the same request: a new link, the old one stops working.
    $this->post(route('team.invitations.store'), ['email' => 'a@example.com', 'role' => 'viewer']);
    $again = session('inertia.flash_data.invitationLinks.links.0.url');
    auth()->logout();
    $this->get($flash['links'][0]['url'])->assertStatus(410);
    $this->get($again)->assertOk();
});

test('a malformed address in the list invites nobody', function (): void {
    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['emails' => 'a@example.com, not-an-address', 'role' => 'viewer'])
        ->assertSessionHasErrors('emails');

    expect(TeamInvitation::query()->count())->toBe(0);
});

test('a list of only existing members is refused', function (): void {
    $member = memberOf($this->team, TeamRole::Viewer);

    $this->actingAs($this->admin)
        ->post(route('team.invitations.store'), ['emails' => $member->email, 'role' => 'viewer'])
        ->assertSessionHasErrors('emails');
});

test('a signed-in account accepts only with a verified address (AUTHN-M1)', function (): void {
    $invitee = User::factory()->unverified()->create(['email' => 'member@example.com']);
    $token = inviteAndCaptureToken($this, $this->admin, 'member@example.com', TeamRole::Viewer);

    $this->actingAs($invitee)->post(route('invitations.accept', $token))->assertSessionHasErrors('token');
    expect($invitee->belongsToTeam($this->team))->toBeFalse();

    $invitee->markEmailAsVerified();
    $this->actingAs($invitee)->post(route('invitations.accept', $token))->assertRedirect(route('dashboard'));
    expect($invitee->fresh()?->roleIn($this->team))->toBe(TeamRole::Viewer);
});

test('removing a member revokes the invitations they sent (AUTHN-6)', function (): void {
    $owner = memberOf($this->team, TeamRole::Owner);
    inviteAndCaptureToken($this, $this->admin, 'second-address@example.com', TeamRole::Admin);

    $this->actingAs($owner)->delete(route('team.members.destroy', Membership::query()->where('user_id', $this->admin->id)->sole()->public_id))->assertRedirect();

    expect(TeamInvitation::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', AuditAction::InvitationRevoked->value)->sole()->meta)->toMatchArray(['reason' => 'inviter_left']);
});

test('a demoted member keeps only the invitations their new role could send (AUTHZ-3)', function (): void {
    $inviter = memberOf($this->team, TeamRole::Owner);
    $owner = memberOf($this->team, TeamRole::Owner);
    inviteAndCaptureToken($this, $inviter, 'owner@example.com', TeamRole::Owner);
    Notification::fake();
    inviteAndCaptureToken($this, $inviter, 'admin@example.com', TeamRole::Admin);

    $this->actingAs($owner)->patch(route('team.members.update', Membership::query()->where('user_id', $inviter->id)->sole()->public_id), ['role' => 'admin'])
        ->assertSessionHasNoErrors();

    expect(TeamInvitation::query()->pluck('email')->all())->toBe(['admin@example.com'])
        ->and(AuditEvent::query()->where('action', AuditAction::InvitationRevoked->value)->sole()->meta)->toMatchArray(['reason' => 'inviter_role_changed']);
});

test('an invitation whose inviter lost the authority to send it can no longer be accepted (AUTHZ-3)', function (): void {
    $token = inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Admin);
    auth()->logout();

    // Demoted without going through ChangeMemberRole (e.g. a race): acceptance re-checks.
    Membership::query()->where('user_id', $this->admin->id)->update(['role' => TeamRole::Viewer->value]);

    $this->post(route('invitations.accept', $token), ['name' => 'New', 'password' => 'a-new-Passw0rd-long', 'password_confirmation' => 'a-new-Passw0rd-long'])
        ->assertSessionHasErrors('token');
    expect(User::query()->withEmail('new@example.com')->exists())->toBeFalse();

    Membership::query()->where('user_id', $this->admin->id)->delete();
    $this->post(route('invitations.accept', $token), ['name' => 'New', 'password' => 'a-new-Passw0rd-long', 'password_confirmation' => 'a-new-Passw0rd-long'])
        ->assertSessionHasErrors('token');
    $this->assertGuest();
});

test('deleting an account revokes the invitations it sent (AUTHN-6)', function (): void {
    inviteAndCaptureToken($this, $this->admin, 'new@example.com', TeamRole::Viewer);

    $this->actingAs($this->admin)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();

    expect(TeamInvitation::query()->count())->toBe(0);
});
