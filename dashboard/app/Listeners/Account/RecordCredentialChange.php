<?php

declare(strict_types=1);

namespace App\Listeners\Account;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Events\Account\AddressProven;
use App\Models\User;
use App\Notifications\AccountSecurityChangedNotification;
use App\Notifications\AddressProvenNotification;
use App\Support\Auth\SignInNotice;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Fortify and the passkeys package change how an account signs in through
 * their own controllers. Each such change (docs/09 R10) is audited, signs
 * out every other session of the account (a borrowed session can't stay in
 * after the owner notices) and is mailed to the account's address. The
 * session that made the change keeps going (EnsureSessionIsCurrent).
 */
final readonly class RecordCredentialChange
{
    public function __construct(
        private RecordAuditEvent $audit,
        private AuthFactory $auth,
        private Request $request,
    ) {}

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->record($event->user, AuditAction::AccountPasswordReset, 'The password of your launchroom account was reset.');
    }

    public function handleTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->record($event->user, AuditAction::AccountTwoFactorEnabled, 'Two-factor sign-in was turned on for your launchroom account.');
    }

    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->record($event->user, AuditAction::AccountTwoFactorDisabled, 'Two-factor sign-in was turned off for your launchroom account.');
    }

    public function handleRecoveryCodesGenerated(RecoveryCodesGenerated $event): void
    {
        $this->record($event->user, AuditAction::AccountRecoveryCodesRegenerated, 'New recovery codes were made for your launchroom account; the old ones no longer work.');
    }

    public function handlePasskeyRegistered(PasskeyRegistered $event): void
    {
        $this->record($event->user, AuditAction::AccountPasskeyAdded, 'A passkey was added to your launchroom account.');
    }

    public function handlePasskeyDeleted(PasskeyDeleted $event): void
    {
        $this->record($event->user, AuditAction::AccountPasskeyRemoved, 'A passkey was removed from your launchroom account.');
    }

    /**
     * The PasswordReset event of the same reset follows and signs out the
     * other sessions; this one says what else is gone.
     */
    public function handleAddressProven(AddressProven $event): void
    {
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::AccountAddressProven,
            actor: new AuditActor(ActorType::User, $event->user->id, $this->request->ip(), $this->truncate($this->request->userAgent())),
            subjectType: 'user',
            subjectId: (string) $event->user->id,
            meta: ['passkeys' => $event->passkeys, 'tokens' => $event->tokens, 'two_factor' => $event->twoFactor],
        ));

        $mail = new AddressProvenNotification($event->passkeys, $event->tokens, $event->twoFactor);
        $event->user->notify($mail);

        if ($this->request->hasSession()) {
            $this->request->session()->flash(SignInNotice::KEY, $mail->summary());
        }
    }

    private function record(mixed $user, AuditAction $action, string $sentence): void
    {
        if (! $user instanceof User || $user->isRobot()) {
            return;
        }

        // The signed-in instance, so its session stores the new epoch.
        $current = $this->auth->guard('web')->user();
        $user = $current instanceof User && $current->id === $user->id ? $current : $user;

        DB::transaction(function () use ($user, $action): void {
            $user->endOtherSessions();

            $this->audit->handle(new AuditEntryData(
                action: $action,
                actor: new AuditActor(ActorType::User, $user->id, $this->request->ip(), $this->truncate($this->request->userAgent())),
                subjectType: 'user',
                subjectId: (string) $user->id,
            ));
        });

        $user->notify(new AccountSecurityChangedNotification($sentence));
    }

    private function truncate(?string $userAgent): ?string
    {
        return $userAgent === null ? null : mb_substr($userAgent, 0, 512);
    }
}
