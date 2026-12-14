<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * What the launchroom Next.js deployment adapter reported about a build
 * (protocol NextBuildInfo, docs/04 §3): versions, standalone entry,
 * middleware, image optimization, cache handler and route counts.
 */
final class NextBuildInfo extends Data
{
    /**
     * @param  list<string>|null  $isrRoutes  prerendered paths with time-based revalidation (first 32)
     */
    public function __construct(
        #[Max(64), Regex(Grammar::SEMVER)]
        public string $adapterVersion,
        #[Max(64), Regex(Grammar::SEMVER)]
        public string $nextVersion,
        public bool $middleware,
        public bool $imageOptimization,
        public bool $sharp,
        public bool $cacheHandler,
        public NextRouteCounts $routes,
        #[Max(128)]
        public ?string $deploymentId = null,
        /** The standalone server relative to the app directory (".next/standalone/server.js"). */
        #[Max(1024)]
        public ?string $serverEntry = null,
        /** "nodejs" or "edge". */
        #[Max(64)]
        public ?string $middlewareRuntime = null,
        public ?array $isrRoutes = null,
        /** Whose cache handler: "launchroom" (the adapter's shared cache, D155) or "own"; null without one. */
        #[In(['launchroom', 'own'])]
        public ?string $cacheHandlerSource = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['isrRoutes' => ['nullable', 'array', 'max:32'], 'isrRoutes.*' => ['string', 'max:1024']];
    }
}
