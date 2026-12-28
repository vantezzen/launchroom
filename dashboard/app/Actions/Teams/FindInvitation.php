<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Models\TeamInvitation;
use App\Support\Crypto\OpaqueToken;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

/**
 * Looks up an invitation by its token (hash lookup, confirmed with
 * hash_equals): the mailed one or the one in the copied link. Null for unknown tokens and revoked invitations (deleted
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

        $query = TeamInvitation::query()->with(['team', 'inviter'])->where(static fn (Builder $query) => $query
            ->where('token_hash', OpaqueToken::hash($token))
            ->orWhere('link_token_hash', OpaqueToken::hash($token)));

        $invitation = ($lock ? $query->lockForUpdate() : $query)->first();

        if ($invitation === null || ! $this->matches($token, $invitation) || ($pendingOnly && ! $invitation->isPending())) {
            return null;
        }

        return $invitation;
    }

    private function matches(#[SensitiveParameter] string $token, TeamInvitation $invitation): bool
    {
        return OpaqueToken::matches($token, $invitation->token_hash)
            || ($invitation->link_token_hash !== null && OpaqueToken::matches($token, $invitation->link_token_hash));
    }
}
