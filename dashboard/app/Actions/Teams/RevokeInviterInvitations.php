<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Models\TeamInvitation;

/**
 * Revokes the open invitations someone sent once they lose the authority
 * behind them (docs/09 R9): all of them when they leave a team or delete
 * their account, and those for a role above their new one when they are
 * demoted. Each is audited like a manual revoke. Runs in the caller's
 * transaction.
 */
final readonly class RevokeInviterInvitations
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  int|null  $teamId  null for every team
     * @param  TeamRole|null  $role  the inviter's new role, or null when they have none
     */
    public function handle(int $inviterId, ?int $teamId, ?TeamRole $role, AuditActor $actor): void
    {
        $invitations = TeamInvitation::query()
            ->where('invited_by', $inviterId)
            ->whereNull('accepted_at')
            ->when($teamId !== null, fn ($query) => $query->where('team_id', $teamId))
            ->lockForUpdate()
            ->get();

        foreach ($invitations as $invitation) {
            if ($role instanceof TeamRole && $role->canGrant($invitation->role)) {
                continue;
            }

            $invitation->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::InvitationRevoked,
                actor: $actor,
                teamId: $invitation->team_id,
                subjectType: 'team_invitation',
                subjectId: $invitation->public_id,
                meta: ['email' => $invitation->email, 'reason' => $role instanceof TeamRole ? 'inviter_role_changed' : 'inviter_left'],
            ));
        }
    }
}
