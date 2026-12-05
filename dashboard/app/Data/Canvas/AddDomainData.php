<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Domains\DomainRedirectData;
use Spatie\LaravelData\Attributes\MergeValidationRules;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * Add a custom domain (docs/05 §5): with `withWww` its www twin redirects to
 * it (the recommended apex + www choice); with `redirect` it is a "Redirect
 * to URL" domain (D126).
 */
#[MergeValidationRules]
final class AddDomainData extends Data
{
    public function __construct(
        #[Min(1), Max(253)]
        public string $hostname,
        #[Max(253)]
        public ?string $redirectTo = null,
        public bool $withWww = false,
        public ?DomainRedirectData $redirect = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'redirect.url' => ['required_with:redirect', 'string', 'max:2048'],
            'redirect.status' => ['integer', 'in:301,308'],
            'redirect.keepPath' => ['boolean'],
        ];
    }
}
