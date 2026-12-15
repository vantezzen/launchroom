<?php

declare(strict_types=1);

namespace App\Events\Account;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Every other session of an account was signed out after a credential
 * change (User::endOtherSessions, docs/09 R10). What those sessions opened
 * outside the request cycle (realtime subscriptions) listens and drops it.
 * Dispatched after the surrounding transaction commits.
 */
final readonly class AccountSessionsEnded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public int $userId,
    ) {}
}
