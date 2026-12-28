<?php

declare(strict_types=1);

namespace App\Data\Teams;

use App\Models\TeamInvitation;
use SensitiveParameter;

/**
 * A new invitation and the token of the link the inviter sees once (docs/09
 * R9). The mailed token is another one and never leaves InviteMember except
 * in the e-mail; never serialize this object.
 */
final readonly class IssuedInvitation
{
    public function __construct(
        public TeamInvitation $invitation,
        #[SensitiveParameter]
        public string $linkToken,
    ) {}
}
