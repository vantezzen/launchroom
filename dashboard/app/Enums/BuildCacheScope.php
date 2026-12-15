<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Environment;

/**
 * The trust domain a build's caches and image belong to (docs/04 §5, docs/09
 * §2): what one build writes into a cache must only be read by builds at
 * least as trusted.
 *
 * - `lasting`: production and persistent environments; mount caches
 *   `<service>`, registry cache `cache/<service>:buildcache`;
 * - `preview`: same-repository previews; mount caches `<service>.preview`,
 *   registry cache `cache/<service>:preview`;
 * - `fork`: previews of fork pull requests (secrets withheld); mount caches
 *   `<service>.fork.<environment>` and no registry cache. Their images are
 *   reused by that preview only (BuildOrchestrator::reusable()).
 *
 * launchroomd derives the same keys and refuses a build whose key doesn't
 * match its scope (BuildInputs.cacheScope, daemon feature `buildCacheScopes`).
 */
enum BuildCacheScope: string
{
    case Lasting = 'lasting';
    case Preview = 'preview';
    case Fork = 'fork';

    public static function of(Environment $environment): self
    {
        return match (true) {
            $environment->secrets_withheld => self::Fork,
            $environment->kind === EnvironmentKind::Preview => self::Preview,
            default => self::Lasting,
        };
    }

    /**
     * Whether an environment of this scope may reuse an image built in
     * another environment of $source's scope (BuildOrchestrator::reusable()
     * applies the same rule in SQL; a fork preview also reuses its own).
     */
    public function reusesFrom(self $source): bool
    {
        return match ($this) {
            self::Lasting => $source === self::Lasting,
            self::Preview, self::Fork => $source !== self::Fork,
        };
    }

    /**
     * The mount cache key (BuildInputs.cacheKey) for a service in an
     * environment (public ids).
     */
    public function cacheKey(string $serviceId, string $environmentId): string
    {
        $service = strtolower($serviceId);

        return match ($this) {
            self::Lasting => $service,
            self::Preview => $service.'.preview',
            self::Fork => $service.'.fork.'.strtolower($environmentId),
        };
    }

    /**
     * BuildInputs.cacheScope: omitted for lasting environments.
     */
    public function protocolValue(): ?string
    {
        return $this === self::Lasting ? null : $this->value;
    }
}
