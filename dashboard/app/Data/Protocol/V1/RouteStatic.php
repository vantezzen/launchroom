<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/**
 * RouteSpec `static` and RoutePath `static` (edges with the `edgeStatic`
 * feature, D149): the route (or path) serves a static site's files instead
 * of proxying. `spa` answers unknown paths with /index.html; `base` is the
 * path the site was built for (removed before the lookup); `fallback` are
 * earlier sites of the same service, newest first, whose hashed assets the
 * edge still serves when the site lacks them (at most 3, all in staticSites).
 */
final class RouteStatic extends Data
{
    public const int MAX_FALLBACK = 3;

    /**
     * @param  list<string>  $fallback
     */
    public function __construct(
        public string $site,
        public bool $spa = false,
        public ?string $base = null,
        public array $fallback = [],
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(Wire::string($wire, 'site'), Wire::nullableBool($wire, 'spa') ?? false, Wire::nullableString($wire, 'base'), Wire::strings($wire, 'fallback') ?? []);
    }

    /**
     * A copy with earlier sites as the fallback (never the site itself,
     * each once, at most MAX_FALLBACK).
     *
     * @param  list<string>  $sites  newest first
     */
    public function withFallback(array $sites): self
    {
        $fallback = array_slice(array_values(array_unique(array_filter($sites, fn (string $site): bool => $site !== $this->site))), 0, self::MAX_FALLBACK);

        return new self($this->site, $this->spa, $this->base, $fallback);
    }

    /**
     * @return array{site: string, spa?: true, base?: string, fallback?: list<string>}
     */
    public function toProtocol(): array
    {
        return [
            'site' => $this->site,
            ...($this->spa ? ['spa' => true] : []),
            ...($this->base === null || $this->base === '' ? [] : ['base' => $this->base]),
            ...($this->fallback === [] ? [] : ['fallback' => $this->fallback]),
        ];
    }
}
