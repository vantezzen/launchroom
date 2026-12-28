<?php

declare(strict_types=1);

namespace App\Events\Account;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A password reset proved an address that wasn't proven, and these were
 * removed from the account (docs/09 R10). Dispatched inside the reset's
 * transaction, so its audit entry is written with it.
 */
final readonly class AddressProven
{
    use Dispatchable;

    public function __construct(
        public User $user,
        public int $passkeys,
        public int $tokens,
        public bool $twoFactor,
    ) {}
}
