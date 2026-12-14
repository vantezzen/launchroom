<?php

declare(strict_types=1);

namespace App\Data\Dns;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Set up DNS for one or more of the team's domains (D156): the plan asks
 * without `fingerprint`, the apply sends the plan's fingerprint back.
 */
final class DnsSetupInput extends Data
{
    /**
     * @param  list<string>  $domains  domain ids (`dom_…`)
     */
    public function __construct(
        #[Min(1), Max(50)]
        public array $domains,
        /** Through Cloudflare's proxy; null: keep what the records or the DNS check show. */
        public ?bool $proxied = null,
        #[Regex(Grammar::HEX64)]
        public ?string $fingerprint = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'domains.*' => ['required', 'string', 'max:40', 'distinct'],
        ];
    }
}
