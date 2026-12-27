<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/**
 * RouteSpec `assets` (edges with the `edgeAssets` feature, D171): the edge
 * answers GET requests under `path` from the files of `versions` (newest
 * first, all in staticSites); a file none of them has goes to the app.
 */
final class RouteAssets extends Data
{
    public const int MAX_VERSIONS = 6;

    /**
     * @param  list<array{site: string, version?: string}>  $versions
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $path,
        public array $versions,
        public array $headers = [],
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(
            Wire::string($wire, 'path'),
            array_map(static fn (object $version): array => self::version(Wire::string($version, 'site'), Wire::nullableString($version, 'version')), Wire::objects($wire, 'versions')),
            Wire::stringMap($wire, 'headers') ?? [],
        );
    }

    /**
     * @return array{site: string, version?: string}
     */
    public static function version(string $site, ?string $version): array
    {
        return ['site' => $site, ...($version === null || $version === '' ? [] : ['version' => $version])];
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return ['path' => $this->path, 'versions' => $this->versions, ...($this->headers === [] ? [] : ['headers' => $this->headers])];
    }
}
