<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * What a `fly.toml` says about an app (FlyToml::parse).
 */
final readonly class FlyTomlConfig
{
    /**
     * @param  array<string, string>  $env  `[env]`
     * @param  array<string, string>  $processes  process group => command
     * @param  list<string>  $httpProcesses  the groups `[http_service]` serves ([] for every group)
     * @param  list<FlyTomlMount>  $mounts
     * @param  list<string>  $notes
     */
    public function __construct(
        public ?string $app = null,
        public ?string $dockerfile = null,
        public ?string $target = null,
        /** `[build] image`: a prebuilt image instead of a build. */
        public ?string $image = null,
        /** `[build] builder` or `buildpacks`: a Buildpacks build. */
        public bool $buildpacks = false,
        public ?string $releaseCommand = null,
        public array $env = [],
        public array $processes = [],
        public ?int $internalPort = null,
        public array $httpProcesses = [],
        public ?string $healthPath = null,
        public array $mounts = [],
        public array $notes = [],
    ) {}

    /** The command of a process group, when fly.toml names one. */
    public function command(string $group): ?string
    {
        return $this->processes[$group] ?? null;
    }

    /** `[http_service]` serves $group. */
    public function serves(string $group): bool
    {
        return $this->internalPort !== null && ($this->httpProcesses === [] || in_array($group, $this->httpProcesses, true));
    }
}
