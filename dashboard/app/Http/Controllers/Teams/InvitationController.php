<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\InviteMember;
use App\Actions\Teams\RevokeInvitation;
use App\Data\Teams\InviteMemberData;
use App\Data\Teams\InviteMembersData;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\Auth\OutgoingMail;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class InvitationController extends Controller
{
    /**
     * Invites one or several people with the same role; each address is its
     * own invitation. Addresses that are already members are skipped and
     * named in the result. The links are flashed once for the inviter to
     * copy (D175).
     */
    public function store(Request $request, InviteMembersData $data, #[CurrentUser] User $user, InviteMember $inviteMember, #[CurrentTeam] Team $team): RedirectResponse
    {
        Gate::authorize('create', [TeamInvitation::class, $team]);

        $field = $data->emails !== null ? 'emails' : 'email';
        $invited = [];
        $skipped = [];

        foreach ($data->addresses() as $address) {
            try {
                $issued = $inviteMember->handle($user, $team, new InviteMemberData($address, $data->role), $this->auditActor($request, $user));
                $invited[] = ['email' => $address, 'url' => route('invitations.show', ['token' => $issued->linkToken])];
            } catch (DomainRuleViolation $e) {
                if ($e->field !== 'email') {
                    throw $e;
                }

                $skipped[$address] = $e->getMessage();
            }
        }

        if ($invited === []) {
            throw ValidationException::withMessages([$field => count($skipped) === 1 ? reset($skipped) : 'Everyone on the list is already a member of the team.']);
        }

        // Only the hash is stored, so this is the one time the links can be shown (docs/09 R9).
        $emailed = OutgoingMail::configured();
        Inertia::flash('invitationLinks', ['emailed' => $emailed, 'links' => $invited]);

        $who = count($invited) === 1 ? $invited[0]['email'] : count($invited).' people';
        $one = count($invited) === 1;
        $message = match (true) {
            $emailed => ($one ? 'Invitation' : 'Invitations')." sent to {$who}.",
            default => "Invited {$who}. ".($one ? 'Copy the link and send it yourself.' : 'Copy the links and send them yourself.'),
        };

        if ($skipped !== []) {
            $message .= ' Already in the team: '.implode(', ', array_keys($skipped)).'.';
        }

        Toast::success($message);

        return back();
    }

    public function destroy(Request $request, TeamInvitation $invitation, #[CurrentUser] User $user, RevokeInvitation $revokeInvitation): RedirectResponse
    {
        Gate::authorize('delete', $invitation);

        $revokeInvitation->handle($invitation, $this->auditActor($request, $user));

        return back();
    }
}
