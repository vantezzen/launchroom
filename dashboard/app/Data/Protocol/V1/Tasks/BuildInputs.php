<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Sealed;
use App\Data\Protocol\V1\SecurityPatch;
use App\Enums\DaemonFeature;
use Spatie\LaravelData\Data;

/**
 * The inputs build and plan tasks share (protocol BuildInputs, embedded in
 * both specs). `cloneToken`, `sshKey` and `env` are sealed at lease time.
 */
final class BuildInputs extends Data
{
    /**
     * @param  list<string>|null  $buildArgs
     * @param  list<SecurityPatch>|null  $securityPatches
     */
    public function __construct(
        public string $service,
        public string $environment,
        public RepoSpec $repo,
        public BuilderSpec $builder,
        public string $platform,
        public string $cacheKey,
        public ?string $deployment = null,
        public ?string $rootDir = null,
        public ?array $buildArgs = null,
        public ?Sealed $cloneToken = null,
        public ?Sealed $sshKey = null,
        public ?Sealed $env = null,
        /** Rebuild without BuildKit's layer cache (daemon feature `buildOptions`, D132); null when cached. */
        public ?bool $noCache = null,
        /** Fixable vulnerabilities the build patches (daemon feature `securityPatches`, D140); build tasks only, null without any. */
        public ?array $securityPatches = null,
        /** The trust domain of the build's caches, `preview` or `fork` (daemon feature `buildCacheScopes`, docs/04 §5); null for lasting environments. */
        public ?string $cacheScope = null,
    ) {}

    /**
     * The repository's (RepoSpec::needsGitProviders()), an inline Dockerfile
     * (docs/20 §6), PHP database drivers (docs/04 §3.1), a build without
     * cache or of one stage (D132), security patches (D140), caches of a
     * preview's own (docs/04 §5).
     *
     * @return list<DaemonFeature>
     */
    public function requiredFeatures(): array
    {
        return array_values(array_filter([
            $this->repo->needsGitProviders() ? DaemonFeature::GitProviders : null,
            $this->builder->dockerfile !== null ? DaemonFeature::GeneratedDockerfile : null,
            $this->builder->phpExtensions !== null ? DaemonFeature::PhpExtensions : null,
            $this->noCache === true || $this->builder->target !== null ? DaemonFeature::BuildOptions : null,
            $this->securityPatches !== null ? DaemonFeature::SecurityPatches : null,
            $this->cacheScope !== null ? DaemonFeature::BuildCacheScopes : null,
        ]));
    }
}
