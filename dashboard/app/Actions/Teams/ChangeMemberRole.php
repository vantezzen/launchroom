<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Events\Teams\MemberAccessChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Changes a member's role. Never above the actor's own role, never one's own
 * role, and a team always keeps at least one owner (docs/09 R9).
 *
 * The actor's and the member's rows are locked together (in id order, so
 * two owners demoting each other wait for one another instead of both
 * passing), and the actor's role is read under that lock, not from a memo.
 * Open invitations the member sent for a role above the new one are revoked.
 */
final readonly class ChangeMemberRole
{
    public function __construct(
        private RecordAuditEvent $audit,
        private RevokeInviterInvitations $revokeInvitations,
    ) {}

    public function handle(User $actor, Membership $membership, TeamRole $role, AuditActor $auditActor): void
    {
        $changed = DB::transaction(function () use ($actor, $membership, $role, $auditActor): bool {
            if ($membership->user_id === $actor->id) {
                throw DomainRuleViolation::on('role', 'You can’t change your own role.');
            }

            $rows = Membership::query()
                ->where('team_id', $membership->team_id)
                ->whereIn('user_id', [$actor->id, $membership->user_id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $membership = $rows->firstWhere('id', $membership->id) ?? throw DomainRuleViolation::on('role', 'This person is no longer a member of the team.');
            $actorRole = $rows->firstWhere('user_id', $actor->id)?->role;

            if (! $actorRole instanceof TeamRole || ! $actorRole->canGrant($membership->role) || ! $actorRole->canGrant($role)) {
                throw DomainRuleViolation::on('role', 'You can’t assign a role above your own.');
            }

            $previous = $membership->role;

            if ($previous === $role) {
                return false;
            }

            if ($previous === TeamRole::Owner) {
                // Lock the owner rows (FOR UPDATE can't be combined with COUNT).
                $owners = count(Membership::query()
                    ->where('team_id', $membership->team_id)
                    ->where('role', TeamRole::Owner->value)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all());

                if ($owners <= 1) {
                    throw DomainRuleViolation::on('role', 'A team needs at least one owner. Make someone else an owner first.');
                }
            }

            $membership->role = $role;
            $membership->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::MemberRoleChanged,
                actor: $auditActor,
                teamId: $membership->team_id,
                subjectType: 'membership',
                subjectId: $membership->public_id,
                meta: ['from' => $previous->value, 'to' => $role->value],
            ));

            $this->revokeInvitations->handle($membership->user_id, $membership->team_id, $role, $auditActor);

            return true;
        });

        if ($changed) {
            event(new MemberAccessChanged($membership->team_id, $membership->user_id));
        }
    }
}
