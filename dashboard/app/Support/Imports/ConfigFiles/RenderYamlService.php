<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * One service of a `render.yaml` (`web`, `pserv`, `worker`, `cron`,
 * `keyvalue`, `redis`), with the environment it is declared in when the
 * Blueprint uses projects.
 */
final readonly class RenderYamlService
{
    /**
     * @param  list<string>  $domains
     * @param  list<RenderYamlVariable>  $variables
     */
    public function __construct(
        public string $name,
        public string $type,
        public ?string $runtime = null,
        public ?string $repo = null,
        public ?string $branch = null,
        public ?string $rootDir = null,
        public ?string $buildCommand = null,
        public ?string $startCommand = null,
        public ?string $preDeployCommand = null,
        public ?string $dockerfilePath = null,
        public ?string $dockerContext = null,
        public ?string $dockerCommand = null,
        public ?string $image = null,
        public ?string $schedule = null,
        public ?int $instances = null,
        /** `scaling.maxInstances`: autoscaling is on. */
        public ?int $autoscaling = null,
        public ?string $healthCheckPath = null,
        public ?string $staticPublishPath = null,
        public ?string $diskPath = null,
        public array $domains = [],
        public array $variables = [],
        public ?string $previews = null,
        public ?string $project = null,
        public ?string $environment = null,
    ) {}

    public function variable(string $key): ?RenderYamlVariable
    {
        return array_find($this->variables, static fn (RenderYamlVariable $variable): bool => $variable->key === $key);
    }

    /**
     * @return list<string>
     */
    public function groups(): array
    {
        return array_values(array_filter(array_map(static fn (RenderYamlVariable $variable): ?string => $variable->group, $this->variables), is_string(...)));
    }
}
