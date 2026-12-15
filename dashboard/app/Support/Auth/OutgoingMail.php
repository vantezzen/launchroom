<?php

declare(strict_types=1);

namespace App\Support\Auth;

/**
 * Whether the dashboard can actually deliver mail. Production defaults to
 * the `array` mailer (D90), which throws every message away, and `log` would
 * write links (secrets) into a log (docs/09 R12): flows that depend on a
 * message arriving (password reset, confirming a new e-mail address) say so
 * or refuse instead of waiting for mail that never comes.
 */
final class OutgoingMail
{
    public static function configured(): bool
    {
        return ! in_array(config()->string('mail.default'), ['log', 'array'], true);
    }
}
