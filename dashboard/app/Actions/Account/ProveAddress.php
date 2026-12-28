<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\RemoteAccess\EndRemoteAccess;
use App\Enums\TaskBackedAccessStatus;
use App\Events\Account\AddressProven;
use App\Events\Teams\MemberAccessChanged;
use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Passkey;

/**
 * A password reset proves an address that wasn't proven before (docs/09
 * R10). Until then anyone with the copied invitation link could have made
 * the account, so everything that signs in to it goes: passkeys, two-factor,
 * API tokens (CLI and AI apps included), sessions and open accesses. Runs
 * in the transaction that sets the new password.
 */
final readonly class ProveAddress
{
    public function __construct(
        private EndRemoteAccess $endAccess,
    ) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $passkeys = Passkey::query()->where('user_id', $user->id)->count();
            $tokens = ApiToken::query()->ownedBy($user)->count();
            Passkey::query()->where('user_id', $user->id)->delete();
            ApiToken::query()->ownedBy($user)->delete();
            $twoFactor = $user->two_factor_secret !== null;

            $user->forceFill([
                'email_verified_at' => now(),
                'email_vouched_at' => null,
                'pending_email' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
            $user->endOtherSessions();

            RemoteAccess::query()
                ->where('user_id', $user->id)
                ->whereIn('status', TaskBackedAccessStatus::nonTerminal())
                ->get()
                ->each(fn (RemoteAccess $access) => $this->endAccess->handle($access, null));

            // Ends console and data sessions and cached preview access after commit.
            foreach (Membership::query()->where('user_id', $user->id)->get(['team_id']) as $membership) {
                event(new MemberAccessChanged($membership->team_id, $user->id));
            }

            event(new AddressProven($user, $passkeys, $tokens, $twoFactor));
        });
    }
}
