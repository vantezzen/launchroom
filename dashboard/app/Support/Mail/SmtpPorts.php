<?php

declare(strict_types=1);

namespace App\Support\Mail;

/**
 * The mail ports many cloud hosts block for outgoing connections, and the
 * sentence that says so when a connection fails there (D175).
 */
final class SmtpPorts
{
    public const array OFTEN_BLOCKED = [25, 465, 587];

    public static function unreachable(string $host, int $port): string
    {
        $message = "Could not reach {$host} on port {$port}.";

        return in_array($port, self::OFTEN_BLOCKED, true)
            ? "{$message} Many hosts block the mail ports 25, 465 and 587. Use port 2525 or 2587 if the mail server offers one."
            : $message;
    }
}
