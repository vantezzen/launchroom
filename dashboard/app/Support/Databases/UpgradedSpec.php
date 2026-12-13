<?php

declare(strict_types=1);

namespace App\Support\Databases;

use App\Data\Services\DatabaseSource;
use App\Data\Services\ServiceSources;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VolumeSpec;
use InvalidArgumentException;

/**
 * An environment spec with one database at another major version on
 * another volume (D148, docs/14 §15): the revision the new version starts
 * from, the revision applied at the switch, and the one a roll back
 * applies. Everything else stays as the spec had it.
 */
final class UpgradedSpec
{
    public static function of(EnvironmentSpec $spec, string $servicePublicId, DatabaseSource $source, VolumeSpec $volume): EnvironmentSpec
    {
        $service = $spec->service($servicePublicId) ?? throw new InvalidArgumentException("The spec has no service {$servicePublicId}.");

        $services = $spec->services;
        $services[$servicePublicId] = new ServiceSpec(
            id: $service->id,
            instanceId: $service->instanceId,
            slug: $service->slug,
            name: $service->name,
            kind: $service->kind,
            parentId: $service->parentId,
            source: ServiceSources::toArray($source),
            icon: $service->icon,
            enabled: $service->enabled,
            branchOverride: $service->branchOverride,
            build: $service->build,
            deploy: $service->deploy,
            scaling: $service->scaling,
            variables: $service->variables,
            connectionVariables: $service->connectionVariables,
            sharedVariableIds: $service->sharedVariableIds,
            domains: $service->domains,
            volumes: [$volume->id => $volume],
            phpExtensions: $service->phpExtensions,
        );

        return new EnvironmentSpec(
            environment: $spec->environment,
            services: $services,
            connections: $spec->connections,
            sharedVariables: $spec->sharedVariables,
            sharedServices: $spec->sharedServices,
        );
    }
}
