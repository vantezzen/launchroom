<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\Account\ProveAddress;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Sets the password from a reset link. The link reached the person through
 * the address or was printed on the server, so it proves an address that
 * wasn't proven before (ProveAddress, which also removes what was set up
 * earlier). With a proven address only the password changes.
 */
final readonly class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(
        private ProveAddress $proveAddress,
    ) {}

    /**
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $input): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->refresh();

            $user->forceFill([
                'password' => $input['password'],
            ])->save();

            if ($user->hasVerifiedEmail()) {
                return;
            }

            $this->proveAddress->handle($user);
        });
    }
}
