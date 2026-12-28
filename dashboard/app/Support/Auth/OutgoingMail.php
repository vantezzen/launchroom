<?php

declare(strict_types=1);

namespace App\Support\Auth;

use App\Models\Mail\MailSettings;

/**
 * Whether this launchroom can deliver mail: the one place that answers it
 * (D175). Settings → Email counts first, then the `MAIL_*` values in
 * `.env`. Production defaults to the `array` mailer (D90), which throws
 * every message away, and `log` would write links (secrets) into a log
 * (docs/09 R12): flows that depend on a message arriving (invitations,
 * alerts, password reset, confirming a new e-mail address) say so or refuse
 * instead of waiting for mail that never comes.
 */
final class OutgoingMail
{
    public static function configured(): bool
    {
        return MailSettings::active() instanceof MailSettings || self::configuredByEnvironment();
    }

    /**
     * The `MAIL_*` values name a mailer that sends. `smtp` without a host is
     * what a half-filled `.env` looks like.
     */
    public static function configuredByEnvironment(): bool
    {
        $mailer = config()->string('mail.default');

        return match ($mailer) {
            'log', 'array' => false,
            'smtp' => filled(config('mail.mailers.smtp.url')) || filled(config('mail.mailers.smtp.host')),
            default => true,
        };
    }
}
