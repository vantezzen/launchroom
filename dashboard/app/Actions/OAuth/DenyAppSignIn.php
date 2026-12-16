<?php

declare(strict_types=1);

namespace App\Actions\OAuth;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Models\User;
use App\Support\OAuth\AuthorizationRequest;

/**
 * A member refuses an AI app's sign-in (docs/16 §7.7).
 */
final readonly class DenyAppSignIn
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(AuthorizationRequest $request, User $user, AuditActor $actor): void
    {
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::AppSignInDenied,
            actor: $actor,
            teamId: $user->current_team_id,
            subjectType: 'oauth_client',
            meta: ['client' => $request->client->name, 'published_by' => $request->client->publishedBy, 'redirect_uri' => $request->redirectUri],
        ));
    }
}
