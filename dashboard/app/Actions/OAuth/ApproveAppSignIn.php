<?php

declare(strict_types=1);

namespace App\Actions\OAuth;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Api\ApproveSignInInput;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\ApiTokenClient;
use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Team;
use App\Models\User;
use App\Services\OAuth\AuthorizationCodes;
use App\Support\OAuth\AuthorizationGrant;
use App\Support\OAuth\AuthorizationRequest;

/**
 * A member lets an AI app in (docs/16 §7.7). No token exists yet: the app
 * gets a code, and ExchangeAuthorizationCode creates the token once the app
 * proves it started the sign-in. Returns the code.
 */
final readonly class ApproveAppSignIn
{
    public function __construct(
        private AuthorizationCodes $codes,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(AuthorizationRequest $request, User $user, ApproveSignInInput $input, AuditActor $actor): string
    {
        $team = Team::query()
            ->where('public_id', $input->team)
            ->whereIn('id', $user->teamIdsQuery())
            ->first();
        $role = $team instanceof Team ? $user->roleIn($team) : null;

        if (! $team instanceof Team || ! $role instanceof TeamRole) {
            throw DomainRuleViolation::on('team', "You aren't a member of that team.");
        }

        $abilities = $input->fullAccess ? [] : $input->abilityList();

        // The exchange checks again; refused here, the person sees why.
        foreach ($abilities as $ability) {
            if (! $ability->heldBy(ApiTokenClient::Mcp)) {
                throw DomainRuleViolation::on('abilities', "\"{$ability->label()}\" isn't available to apps.");
            }

            if (! $user->mayHoldAbility($team, $ability)) {
                throw DomainRuleViolation::on('abilities', "Your role in {$team->name} can't use \"{$ability->label()}\", so an app can't either.");
            }
        }

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::AppSignInApproved,
            actor: $actor,
            teamId: $team->id,
            subjectType: 'oauth_client',
            meta: ['client' => $request->client->name, 'published_by' => $request->client->publishedBy, 'redirect_uri' => $request->redirectUri],
        ));

        return $this->codes->issue(new AuthorizationGrant(
            clientId: $request->client->id,
            clientName: $request->client->name,
            redirectUri: $request->redirectUri,
            codeChallenge: $request->codeChallenge,
            userId: $user->id,
            sessionEpoch: $user->session_epoch,
            teamId: $team->id,
            abilities: $abilities,
            fullAccess: $input->fullAccess,
            expiresInDays: $input->expiresInDays,
            ip: $actor->ip,
            userAgent: $actor->userAgent,
        ));
    }
}
