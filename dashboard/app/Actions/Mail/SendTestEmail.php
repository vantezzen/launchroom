<?php

declare(strict_types=1);

namespace App\Actions\Mail;

use App\Exceptions\DomainRuleViolation;
use App\Models\User;
use App\Notifications\TestEmailNotification;
use App\Services\Mail\InstanceMail;
use App\Support\Auth\OutgoingMail;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Send test email" (D175): one message to the signed-in owner, sent now so
 * the page can show what the provider said. Returns null when it was
 * accepted, else the reason.
 */
final class SendTestEmail
{
    public function handle(User $user): ?string
    {
        if (! OutgoingMail::configured()) {
            throw DomainRuleViolation::on('test', 'Set up email first.');
        }

        try {
            $user->notifyNow(new TestEmailNotification);
        } catch (Throwable $e) {
            // Class only: a transport's exception can carry the SMTP dialogue.
            Log::warning('test email failed', ['exception' => $e::class]);

            return InstanceMail::explain($e);
        }

        return null;
    }
}
