<?php

declare(strict_types=1);

namespace App\Enums\Mail;

use App\Data\Services\ExternalSource;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalPresetDefinition;

/**
 * How this launchroom sends its own mail (D175). Each case is an external
 * service preset (D162), which knows the fields, the SMTP host and the
 * read-only check.
 */
enum MailProvider: string
{
    case Resend = 'resend';
    case Postmark = 'postmark';
    case Ses = 'ses';
    case Smtp = 'smtp';

    public function preset(): ExternalPresetDefinition
    {
        return ExternalCatalog::get($this->value);
    }

    public function source(): ExternalSource
    {
        return new ExternalSource($this->value);
    }

    public function label(): string
    {
        return $this->preset()->label();
    }

    /** Sent through the provider's HTTPS API, so blocked mail ports don't matter. */
    public function usesApi(): bool
    {
        return $this !== self::Smtp;
    }

    /**
     * The STARTTLS port for the servers' fallback notice, which can only
     * speak SMTP (D90): the providers' documented alternatives to 587,
     * which many hosts block. Null: the port people entered.
     */
    public function relayPort(): ?int
    {
        return match ($this) {
            self::Resend, self::Ses => 2587,
            self::Postmark => 2525,
            self::Smtp => null,
        };
    }
}
