<?php

declare(strict_types=1);

namespace App\Actions\Instance;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Admin escape hatch for a locked-out instance owner (docs/11 §2: run on the
 * server through `./launchroom reset-owner-2fa EMAIL`, i.e. with host access).
 * Removes the owner's TOTP secret and recovery codes; the password stays and
 * they can set two-factor up again (recommended, not required: docs/09 R10).
 * Every open session and "remember me" login of the owner is signed out
 * (docs/09 R10). Audited.
 */
final readonly class ResetOwnerTwoFactor
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(string $email, AuditActor $actor): User
    {
        return DB::transaction(function () use ($email, $actor): User {
            $owner = User::query()
                ->withEmail($email)
                ->where('is_instance_owner', true)
                ->lockForUpdate()
                ->first();

            if (! $owner instanceof User) {
                throw DomainRuleViolation::on('email', 'No instance owner has this e-mail address.');
            }

            $owner->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
            $owner->endOtherSessions();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::OwnerTwoFactorReset,
                actor: $actor,
                subjectType: 'user',
                subjectId: (string) $owner->id,
            ));

            return $owner;
        });
    }
}
