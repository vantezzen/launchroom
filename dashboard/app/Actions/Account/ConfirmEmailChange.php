<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Makes the pending e-mail the account's address once the link sent to it is
 * opened (docs/09 R10): verified at once, unique again under the row lock,
 * the old address told, and every other session signed out (the address is
 * the account's recovery channel). $user must be the signed-in instance, so
 * the session confirming it keeps going.
 */
final readonly class ConfirmEmailChange
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(User $user, string $hash, AuditActor $actor): void
    {
        $previous = DB::transaction(function () use ($user, $hash, $actor): string {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->refresh();

            $pending = $user->pending_email;

            if ($pending === null || ! hash_equals(hash('sha256', $pending), $hash)) {
                throw DomainRuleViolation::on('email', 'This confirmation link is no longer valid. Change your email address again to get a new one.');
            }

            if (User::query()->withEmail($pending)->whereKeyNot($user->id)->exists()) {
                throw DomainRuleViolation::on('email', 'Another account uses this address now.');
            }

            $previous = $user->email;

            $user->forceFill([
                'email' => $pending,
                'pending_email' => null,
                'email_verified_at' => now(),
                'email_vouched_at' => null,
            ])->save();

            $user->endOtherSessions();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::AccountEmailChanged,
                actor: $actor,
                subjectType: 'user',
                subjectId: (string) $user->id,
            ));

            return $previous;
        });

        Notification::route('mail', $previous)->notify(new EmailChangedNotification($user->name));
    }
}
