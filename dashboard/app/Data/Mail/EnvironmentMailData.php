<?php

declare(strict_types=1);

namespace App\Data\Mail;

use App\Support\Auth\OutgoingMail;
use Spatie\LaravelData\Data;

/**
 * What the `MAIL_*` values in `.env` set up (no login), for Settings → Email.
 */
final class EnvironmentMailData extends Data
{
    public function __construct(
        public string $mailer,
        /** `smtp.example.com:587`; null for mailers without a server. */
        public ?string $server,
        public string $fromAddress,
    ) {}

    /** Null while `.env` sets up no mail. */
    public static function current(): ?self
    {
        if (! OutgoingMail::configuredByEnvironment()) {
            return null;
        }

        $mailer = config()->string('mail.default');
        $host = config('mail.mailers.smtp.host');
        $port = config('mail.mailers.smtp.port');
        $from = config('mail.from.address');

        return new self(
            $mailer,
            $mailer === 'smtp' && is_string($host) && $host !== '' ? $host.(is_numeric($port) ? ":{$port}" : '') : null,
            is_string($from) ? $from : '',
        );
    }
}
