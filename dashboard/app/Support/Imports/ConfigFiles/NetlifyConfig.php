<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * What launchroom reads from a `netlify.toml` (NetlifyToml::parse). The
 * build environment holds values as written in the repository; callers
 * seal them before they go anywhere.
 */
final readonly class NetlifyConfig
{
    /**
     * @param  array<string, array<string, string>>  $environment  context (`build`, `production`, `deploy-preview`, `branch-deploy`, a branch name, `dev`) => KEY => value
     * @param  list<PathRule>  $redirects
     * @param  list<HeaderRule>  $headers
     * @param  array<string, string>  $schedules  function name => cron
     * @param  list<string>  $edgeFunctions  functions declared in `[[edge_functions]]`
     * @param  list<string>  $plugins  build plugin packages
     * @param  list<string>  $notes
     */
    public function __construct(
        public ?string $base = null,
        public ?string $command = null,
        public ?string $publish = null,
        public ?string $functions = null,
        public ?string $productionCommand = null,
        public ?string $productionPublish = null,
        public array $environment = [],
        public array $redirects = [],
        public array $headers = [],
        public array $schedules = [],
        public array $edgeFunctions = [],
        public array $plugins = [],
        public array $notes = [],
    ) {}

    /** The build command production deploys run. */
    public function buildCommand(): ?string
    {
        return $this->productionCommand ?? $this->command;
    }

    public function publishDirectory(): ?string
    {
        return $this->productionPublish ?? $this->publish;
    }
}
