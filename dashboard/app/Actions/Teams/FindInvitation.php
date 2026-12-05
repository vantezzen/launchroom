<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Models\TeamInvitation;
use App\Support\Crypto\OpaqueToken;
use SensitiveParameter;

/**
 * Looks up an invitation by its token (hash lookup, confirmed with
 * hash_equals). Null for unknown tokens and revoked invitations (deleted
 * rows), and by default for used or expired ones too; `$pendingOnly: false`
 * returns those as well, for the "expired or already used" page (it names
 * who to ask).
 */
final class FindInvitation
{
    public function handle(#[SensitiveParameter] string $token, bool $lock = false, bool $pendingOnly = true): ?TeamInvitation
    {
        if (! OpaqueToken::isWellFormed($token, TeamInvitation::TOKEN_PREFIX)) {
            return null;
        }

        $query = TeamInvitation::query()->with(['team', 'inviter'])->where('token_hash', OpaqueToken::hash($token));

        $invitation = ($lock ? $query->lockForUpdate() : $query)->first();

        if ($invitation === null || ! OpaqueToken::matches($token, $invitation->token_hash) || ($pendingOnly && ! $invitation->isPending())) {
            return null;
        }

        return $invitation;
    }
}
