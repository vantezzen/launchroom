<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Teams\AcceptInvitationData;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Membership;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\Crypto\OpaqueToken;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Accepts an invitation, either for the signed-in user (whose verified
 * e-mail must match) or by creating the invitee's account: registration is
 * invite-only (docs/09 R10). Accepting is single use. A new account's address
 * is proven only by the mailed token; through the copied link, which the
 * inviter saw, it is vouched for and works in this team.
 *
 * The invitation only carries the inviter's authority while they still have
 * it: the inviter must still be a member who may grant the invited role
 * (docs/09 R9), so an invitation can't bring back someone who was removed.
 */
final readonly class AcceptInvitation
{
    public function __construct(
        private FindInvitation $findInvitation,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(#[SensitiveParameter] string $token, ?User $user, ?AcceptInvitationData $account, AuditActor $actor): User
    {
        return DB::transaction(function () use ($token, $user, $account, $actor): User {
            $invitation = $this->findInvitation->handle($token, lock: true);

            if (! $invitation instanceof TeamInvitation) {
                throw DomainRuleViolation::on('token', 'This invitation is invalid, expired or has already been used.');
            }

            $inviterRole = $invitation->invited_by === null ? null : Membership::query()
                ->where('team_id', $invitation->team_id)
                ->where('user_id', $invitation->invited_by)
                ->lockForUpdate()
                ->first()?->role;

            if (! $inviterRole instanceof TeamRole || ! $inviterRole->canGrant($invitation->role)) {
                throw DomainRuleViolation::on('token', 'The person who invited you can no longer add members with this role. Ask the team for a new invitation.');
            }

            if ($user instanceof User) {
                if (User::normalizeEmail($user->email) !== User::normalizeEmail($invitation->email)) {
                    throw DomainRuleViolation::on('token', 'This invitation was sent to a different email address.');
                }

                // The address must be proven, not just typed into a profile.
                if (! $user->hasVerifiedEmail()) {
                    throw DomainRuleViolation::on('token', 'Confirm your email address first, then open the invitation again.');
                }
            } else {
                if (User::query()->withEmail($invitation->email)->exists()) {
                    throw DomainRuleViolation::on('token', 'An account with this email already exists. Log in to accept the invitation.');
                }

                if (! $account instanceof AcceptInvitationData) {
                    throw DomainRuleViolation::on('name', 'Enter your name and a password to create your account.');
                }

                $user = User::query()->create([
                    'name' => $account->name,
                    'email' => $invitation->email,
                    'password' => $account->password,
                ]);
                $mailed = OpaqueToken::matches($token, $invitation->token_hash);
                $user->forceFill([$mailed ? 'email_verified_at' : 'email_vouched_at' => now()])->save();
            }

            if (! $user->belongsToTeam($invitation->team_id)) {
                Membership::query()->create([
                    'team_id' => $invitation->team_id,
                    'user_id' => $user->id,
                    'role' => $invitation->role,
                ]);
            }

            $user->forceFill(['current_team_id' => $invitation->team_id])->save();

            $invitation->forceFill(['accepted_at' => now()])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::InvitationAccepted,
                actor: $actor->type === ActorType::User ? $actor : new AuditActor(ActorType::User, $user->id, $actor->ip, $actor->userAgent),
                teamId: $invitation->team_id,
                subjectType: 'team_invitation',
                subjectId: $invitation->public_id,
                meta: ['role' => $invitation->role->value],
            ));

            return $user;
        });
    }
}
