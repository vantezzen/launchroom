<?php

declare(strict_types=1);

namespace App\Data\Mail;

use App\Data\External\ExternalCheckData;
use App\Enums\Mail\MailProvider;
use App\Models\Mail\MailSettings;
use Spatie\LaravelData\Data;

/**
 * The saved email settings as the page shows them: a secret field is only
 * known to be set.
 */
final class MailSettingsData extends Data
{
    /**
     * @param  array<string, string>  $values  non-secret fields, key => value
     */
    public function __construct(
        public MailProvider $provider,
        public string $providerName,
        public string $logo,
        public array $values,
        public string $fromAddress,
        public string $fromName,
        public ?ExternalCheckData $lastCheck,
        public ?string $updatedAt,
    ) {}

    public static function fromModel(MailSettings $settings): self
    {
        return new self(
            $settings->provider,
            $settings->provider->label(),
            $settings->provider->preset()->logo(),
            $settings->settings,
            $settings->from_address,
            $settings->from_name,
            $settings->last_check,
            $settings->updated_at?->toIso8601ZuluString(),
        );
    }
}
