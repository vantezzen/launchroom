<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MergeValidationRules;
use Spatie\LaravelData\Data;

/**
 * The routing editor of one domain (D127): its second port, response
 * headers, IP allow-list and path rules, plus the target of a redirect
 * domain, its rate limit (D147; null: off) and its bot protection (D158;
 * null: off). The shape is checked here; the grammar and the deny-list by
 * App\Support\Ingress\RouteRules in App\Actions\Domains\UpdateDomainRouting.
 */
#[MergeValidationRules]
final class DomainRoutingData extends Data
{
    /**
     * @param  list<DomainHeaderData>  $headers
     * @param  list<string>  $allowFrom
     * @param  list<DomainPathData>  $paths
     */
    public function __construct(
        public ?int $targetPort = null,
        #[DataCollectionOf(DomainHeaderData::class)]
        public array $headers = [],
        public array $allowFrom = [],
        #[DataCollectionOf(DomainPathData::class)]
        public array $paths = [],
        public ?DomainRedirectData $redirect = null,
        public ?DomainRateLimitData $rateLimit = null,
        public ?DomainBotCheckData $botCheck = null,
    ) {}

    /**
     * Only response headers (name => value), as an imported or templated
     * domain brings them (D127).
     *
     * @param  array<string, string>  $headers
     */
    public static function forHeaders(array $headers): self
    {
        return new self(headers: array_map(
            static fn (int|string $name, string $value): DomainHeaderData => new DomainHeaderData((string) $name, $value),
            array_keys($headers),
            array_values($headers),
        ));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'targetPort' => ['nullable', 'integer', 'min:1', 'max:65535'],
            // Omitted lists are empty: the editor always sends them, API clients may not.
            'headers' => ['sometimes', 'array', 'list'],
            'headers.*.name' => ['required', 'string', 'max:64'],
            'headers.*.value' => ['present', 'nullable', 'string', 'max:1024'],
            'allowFrom' => ['sometimes', 'array', 'list'],
            'allowFrom.*' => ['required', 'string', 'max:50'],
            'paths' => ['sometimes', 'array', 'list'],
            'paths.*.prefix' => ['required', 'string', 'max:128'],
            'paths.*.service' => ['required', 'string', 'max:40'],
            'paths.*.strip' => ['boolean'],
            'redirect.url' => ['required_with:redirect', 'string', 'max:2048'],
            'redirect.status' => ['integer', 'in:301,308'],
            'redirect.keepPath' => ['boolean'],
            'rateLimit' => ['nullable', 'array'],
            'rateLimit.mode' => ['required_with:rateLimit', 'string', 'in:log,block'],
            'rateLimit.rules' => ['required_with:rateLimit', 'array', 'list'],
            'rateLimit.rules.*.prefix' => ['nullable', 'string', 'max:128'],
            'rateLimit.rules.*.requests' => ['required', 'integer'],
            'rateLimit.rules.*.windowSeconds' => ['required', 'integer'],
            'rateLimit.except' => ['sometimes', 'array', 'list'],
            'rateLimit.except.*' => ['required', 'string', 'max:128'],
            'botCheck' => ['nullable', 'array'],
            'botCheck.mode' => ['required_with:botCheck', 'string', 'in:log,on'],
            'botCheck.except' => ['sometimes', 'array', 'list'],
            'botCheck.except.*' => ['required', 'string', 'max:128'],
        ];
    }
}
