<?php

declare(strict_types=1);

namespace App\Data\Mail;

use App\Enums\Mail\MailProvider;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Email;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * Settings → Email, the form. `values` are the provider's fields; a secret
 * left empty keeps the stored one. The preset validates each field
 * (App\Support\External\ExternalPresetVariables).
 */
final class SaveMailSettingsData extends Data
{
    /**
     * @param  array<string, string|null>  $values
     */
    public function __construct(
        public MailProvider $provider,
        #[Hidden]
        public array $values,
        #[Email, Max(254)]
        public string $fromAddress,
        #[Max(100), Regex('/^[^\x00-\x1F\x7F]+$/Du')]
        public string $fromName,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            'values' => ['present', 'array', 'max:8'],
            'values.*' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
