<?php

declare(strict_types=1);

namespace App\Data\OAuth;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;

/**
 * What launchroom uses of a dynamic client registration (RFC 7591 §2).
 */
final class RegisterClientInput extends Data
{
    /**
     * @param  list<string>  $redirectUris
     */
    public function __construct(
        #[MapInputName('redirect_uris')]
        public array $redirectUris,
        #[MapInputName('client_name')]
        public ?string $clientName = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['redirect_uris' => ['required', 'array', 'list'], 'redirect_uris.*' => ['string']];
    }
}
