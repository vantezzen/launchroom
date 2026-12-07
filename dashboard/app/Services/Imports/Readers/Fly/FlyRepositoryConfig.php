<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Fly;

use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceServiceKind;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\FlyToml;
use App\Support\Imports\ConfigFiles\FlyTomlConfig;
use App\Support\Imports\SealedValues;

/**
 * What an app's fly.toml adds to its services once the user picked the
 * repository (docs/25 §2.4): the Dockerfile and build target, process
 * commands the Machines don't carry, the release command, the HTTP port
 * and health path, and `[env]` keys the Machines don't set. Applies to
 * every service of the app the picked service belongs to. A file
 * launchroom can't read is a warning; each note is added once.
 */
final readonly class FlyRepositoryConfig
{
    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * @param  array<string, string>  $files
     */
    public function apply(SourceInventory $inventory, string $serviceRef, array $files): void
    {
        if (! isset($files[FlyToml::FILE])) {
            return;
        }

        $app = explode('/', $serviceRef, 2)[0];
        $services = [];

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    if (str_starts_with($service->ref, $app.'/') && $service->git !== null) {
                        $services[] = $service;
                    }
                }
            }
        }

        if ($services === []) {
            return;
        }

        try {
            $config = FlyToml::parse($files[FlyToml::FILE]);
        } catch (ConfigFileInvalid $e) {
            $this->warn($inventory, $e->getMessage());

            return;
        }

        $name = $services[0]->name;

        foreach ($services as $service) {
            $this->service($service, $config);
        }

        foreach ($config->notes as $note) {
            $this->warn($inventory, "{$name}: {$note}");
        }

        if ($config->image !== null) {
            $this->warn($inventory, "{$name}: fly.toml deploys the image {$config->image}; launchroom builds the repository instead. Check the first build.");
        }
    }

    private function service(SourceService $service, FlyTomlConfig $config): void
    {
        $group = $this->group($service->ref);

        if ($config->dockerfile !== null || $config->target !== null) {
            $service->build = new SourceBuild(SourceBuilder::Dockerfile, dockerfile: $config->dockerfile ?? 'Dockerfile', target: $config->target);
        } elseif ($config->buildpacks) {
            $service->build = new SourceBuild(SourceBuilder::Buildpacks);
        }

        if ($service->kind === SourceServiceKind::Cron) {
            return;
        }

        $service->start ??= $group === null ? null : $config->command($group);

        if ($service->kind === SourceServiceKind::App) {
            $service->release ??= $config->releaseCommand;

            if ($group !== null && $config->serves($group)) {
                $service->port ??= $config->internalPort;
                $service->healthPath ??= $config->healthPath;
            }
        }

        $keys = array_map(static fn (SourceVariable $variable): string => $variable->key, $service->variables);

        foreach ($config->env as $key => $value) {
            if (! in_array($key, $keys, true) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
                $service->variables[] = new SourceVariable(key: $key, value: $this->values->seal($value));
            }
        }
    }

    private function warn(SourceInventory $inventory, string $warning): void
    {
        if (! in_array($warning, $inventory->warnings, true)) {
            $inventory->warnings[] = $warning;
        }
    }

    /** The process group of a service ref (`<app id>/<group>`); null for a scheduled Machine. */
    private function group(string $ref): ?string
    {
        $group = explode('/', $ref, 2)[1] ?? null;

        return $group === null || str_starts_with($group, 'machine:') ? null : $group;
    }
}
