<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why `GET …/env` left secrets out (docs/16 §3.3). The CLI turns it into a
 * sentence and what to do about it.
 */
enum WithheldReason: string
{
    /** `secrets=1` wasn't asked. */
    case NotRequested = 'not_requested';

    /** The person may read them, the token lacks `secrets:read`. */
    case Token = 'token';

    /** The person's role can't read secrets. */
    case Role = 'role';

    /** The person may read secrets outside production only, and this is production. */
    case Production = 'production';

    /** The same, and production uses or used these values too. */
    case UsedInProduction = 'used_in_production';
}
