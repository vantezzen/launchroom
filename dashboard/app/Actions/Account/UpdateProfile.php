<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Notifications\EmailChangedNotification;
use App\Support\Auth\OutgoingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Name and e-mail of the signed-in account (docs/09 R10). A new e-mail is
 * only requested: it waits in `pending_email` until the link sent to it is
 * opened (ConfirmEmailChange), so the account keeps a verified address that
 * signs in and receives resets, and nobody can claim an address they don't
 * read. The current address hears about the request. Without working mail
 * the change is refused, since it could never be confirmed. Entering the
 * current address again drops a pending change; entering the pending one
 * again sends a new link.
 */
final readonly class UpdateProfile
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(User $user, string $name, string $email, AuditActor $actor): void
    {
        $email = User::normalizeEmail($email);

        $requested = DB::transaction(function () use ($user, $name, $email, $actor): bool {
            $user->name = $name;
            $requested = $email !== $user->email;

            if ($requested && ! OutgoingMail::configured()) {
                throw DomainRuleViolation::on('email', 'Mail isn’t set up on this launchroom, so a new address can’t be confirmed. Set up mail first.');
            }

            // A confirmed change would prove the new address and keep what the
            // maker of the account set up (ProveAddress).
            if ($requested && $user->email_vouched_at !== null) {
                throw DomainRuleViolation::on('email', 'Confirm your current address before you change it.');
            }

            $user->pending_email = $requested ? $email : null;
            $user->save();

            if ($requested) {
                $this->audit->handle(new AuditEntryData(
                    action: AuditAction::AccountEmailChangeRequested,
                    actor: $actor,
                    subjectType: 'user',
                    subjectId: (string) $user->id,
                ));
            }

            return $requested;
        });

        if (! $requested) {
            return;
        }

        $url = URL::temporarySignedRoute('profile.email.confirm', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => hash('sha256', $email),
        ]);

        Notification::route('mail', $email)->notify(new ConfirmEmailChangeNotification($user->name, $url));
        Notification::route('mail', $user->email)->notify(new EmailChangedNotification($user->name, pending: true));
    }
}
