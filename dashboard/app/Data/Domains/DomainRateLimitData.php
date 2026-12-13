<?php

declare(strict_types=1);

namespace App\Data\Domains;

use App\Enums\Domains\RateLimitMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A domain's rate limit at the edge (D147, docs/22 §6.8): `block` answers
 * requests over a rule with a 429 page and Retry-After, `log` only counts
 * them. Requests under an `except` prefix are never counted. Off is no
 * rate limit (null on the domain). Checked by grammar in
 * App\Actions\Domains\UpdateDomainRouting and again by launchroomd.
 */
final class DomainRateLimitData extends Data
{
    /**
     * @param  list<DomainRateLimitRuleData>  $rules
     * @param  list<string>  $except
     */
    public function __construct(
        public RateLimitMode $mode,
        #[DataCollectionOf(DomainRateLimitRuleData::class)]
        public array $rules = [],
        public array $except = [],
    ) {}

    /**
     * The protocol shape (`RouteSpec.rateLimit`).
     *
     * @return array{mode: string, rules: list<array{prefix?: string, requests: int, windowSeconds: int}>, except?: list<string>}
     */
    public function toRoute(): array
    {
        return [
            'mode' => $this->mode->value,
            'rules' => array_map(static fn (DomainRateLimitRuleData $rule): array => [
                ...($rule->prefix === null ? [] : ['prefix' => $rule->prefix]),
                'requests' => $rule->requests,
                'windowSeconds' => $rule->windowSeconds,
            ], $this->rules),
            ...($this->except === [] ? [] : ['except' => $this->except]),
        ];
    }
}
