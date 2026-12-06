<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use App\Support\Variables\VariableKey;

/**
 * A Render Blueprint, `render.yaml` (https://render.com/docs/blueprint-spec):
 * services, Postgres databases and environment groups, at the top level,
 * inside `projects[].environments[]` or `ungrouped`. Readers use it for
 * what Render's API doesn't say: which variable reads which database or
 * service (`fromDatabase`, `fromService`), preview values and preview
 * settings. Pure; ≤ 256 KiB with RepositoryYaml's limits, ≤ 200 services,
 * ≤ 500 variables per service.
 */
final readonly class RenderYaml
{
    public const string FILE = 'render.yaml';

    public const int MAX_BYTES = 262144;

    public const int MAX_SERVICES = 200;

    public const int MAX_VARIABLES = 500;

    /**
     * @param  list<RenderYamlService>  $services
     * @param  list<RenderYamlDatabase>  $databases
     * @param  array<string, list<RenderYamlVariable>>  $groups  envVarGroups by name
     */
    public function __construct(
        public array $services = [],
        public array $databases = [],
        public array $groups = [],
        /** `previews.generation` (`automatic`, `manual`, `off`). */
        public ?string $previews = null,
    ) {}

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $text): self
    {
        $data = RepositoryYaml::parse($text, self::FILE, self::MAX_BYTES);
        $services = [];
        $databases = [];
        $groups = [];
        $scopes = [[$data, null, null], [RepositoryYaml::map($data, 'ungrouped'), null, null]];

        foreach (RepositoryYaml::rows($data, 'projects') as $project) {
            foreach (RepositoryYaml::rows($project, 'environments') as $environment) {
                $scopes[] = [$environment, RepositoryYaml::string($project, 'name'), RepositoryYaml::string($environment, 'name')];
            }
        }

        foreach ($scopes as [$scope, $project, $environment]) {
            foreach (RepositoryYaml::rows($scope, 'services') as $row) {
                $name = RepositoryYaml::string($row, 'name');

                if ($name !== null && count($services) < self::MAX_SERVICES) {
                    $services[] = self::declared($row, $name, $project, $environment);
                }
            }

            foreach (RepositoryYaml::rows($scope, 'databases') as $row) {
                $name = RepositoryYaml::string($row, 'name');

                if ($name !== null) {
                    $databases[] = new RenderYamlDatabase(
                        name: $name,
                        databaseName: RepositoryYaml::string($row, 'databaseName'),
                        user: RepositoryYaml::string($row, 'user'),
                        version: RepositoryYaml::string($row, 'postgresMajorVersion'),
                        allowList: self::allowList($row),
                        project: $project,
                        environment: $environment,
                    );
                }
            }

            foreach (RepositoryYaml::rows($scope, 'envVarGroups') as $row) {
                $name = RepositoryYaml::string($row, 'name');

                if ($name !== null) {
                    $groups[$name] = self::variables($row);
                }
            }
        }

        return new self($services, $databases, $groups, RepositoryYaml::string(RepositoryYaml::map($data, 'previews'), 'generation'));
    }

    public function service(string $name): ?RenderYamlService
    {
        return array_find($this->services, static fn (RenderYamlService $service): bool => $service->name === $name);
    }

    public function database(string $name): ?RenderYamlDatabase
    {
        return array_find($this->databases, static fn (RenderYamlDatabase $database): bool => $database->name === $name);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private static function declared(array $row, string $name, ?string $project, ?string $environment): RenderYamlService
    {
        $disk = RepositoryYaml::map($row, 'disk');
        $image = RepositoryYaml::map($row, 'image');
        $scaling = RepositoryYaml::map($row, 'scaling');

        return new RenderYamlService(
            name: $name,
            type: RepositoryYaml::string($row, 'type') ?? 'web',
            runtime: RepositoryYaml::string($row, 'runtime') ?? RepositoryYaml::string($row, 'env'),
            repo: RepositoryYaml::string($row, 'repo'),
            branch: RepositoryYaml::string($row, 'branch'),
            rootDir: RepositoryYaml::string($row, 'rootDir'),
            buildCommand: RepositoryYaml::string($row, 'buildCommand'),
            startCommand: RepositoryYaml::string($row, 'startCommand'),
            preDeployCommand: RepositoryYaml::string($row, 'preDeployCommand'),
            dockerfilePath: RepositoryYaml::string($row, 'dockerfilePath'),
            dockerContext: RepositoryYaml::string($row, 'dockerContext'),
            dockerCommand: RepositoryYaml::string($row, 'dockerCommand'),
            image: RepositoryYaml::string($image, 'url'),
            schedule: RepositoryYaml::string($row, 'schedule'),
            instances: is_int($row['numInstances'] ?? null) ? $row['numInstances'] : null,
            autoscaling: is_int($scaling['maxInstances'] ?? null) ? $scaling['maxInstances'] : null,
            healthCheckPath: RepositoryYaml::string($row, 'healthCheckPath'),
            staticPublishPath: RepositoryYaml::string($row, 'staticPublishPath'),
            diskPath: RepositoryYaml::string($disk, 'mountPath'),
            domains: array_values(array_filter(array_map(static fn (mixed $domain): ?string => is_string($domain) && trim($domain) !== '' ? strtolower(trim($domain)) : null, is_array($row['domains'] ?? null) ? $row['domains'] : []), is_string(...))),
            variables: self::variables($row),
            previews: RepositoryYaml::string(RepositoryYaml::map($row, 'previews'), 'generation'),
            project: $project,
            environment: $environment,
        );
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<RenderYamlVariable>
     */
    private static function variables(array $row): array
    {
        $variables = [];

        foreach (RepositoryYaml::rows($row, 'envVars') as $entry) {
            if (count($variables) >= self::MAX_VARIABLES) {
                break;
            }

            $group = RepositoryYaml::string($entry, 'fromGroup');
            $key = RepositoryYaml::string($entry, 'key');

            if ($group !== null) {
                $variables[] = new RenderYamlVariable(key: null, group: $group);

                continue;
            }

            if ($key === null || ! VariableKey::isValid($key)) {
                continue;
            }

            $database = RepositoryYaml::map($entry, 'fromDatabase');
            $service = RepositoryYaml::map($entry, 'fromService');

            $variables[] = new RenderYamlVariable(
                key: $key,
                value: array_key_exists('value', $entry) && is_scalar($entry['value']) ? (is_bool($entry['value']) ? ($entry['value'] ? 'true' : 'false') : (string) $entry['value']) : null,
                previewValue: array_key_exists('previewValue', $entry) && is_scalar($entry['previewValue']) ? (string) $entry['previewValue'] : null,
                generated: ($entry['generateValue'] ?? false) === true,
                prompted: ($entry['sync'] ?? true) === false,
                fromDatabase: RepositoryYaml::string($database, 'name'),
                fromService: RepositoryYaml::string($service, 'name'),
                fromServiceType: RepositoryYaml::string($service, 'type'),
                property: RepositoryYaml::string($database === [] ? $service : $database, 'property'),
                envVarKey: RepositoryYaml::string($service, 'envVarKey'),
            );
        }

        return $variables;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<string>|null null when the file doesn't set one
     */
    private static function allowList(array $row): ?array
    {
        if (! array_key_exists('ipAllowList', $row)) {
            return null;
        }

        return array_values(array_filter(array_map(static fn (array $entry): ?string => RepositoryYaml::string($entry, 'source'), RepositoryYaml::rows($row, 'ipAllowList')), is_string(...)));
    }
}
