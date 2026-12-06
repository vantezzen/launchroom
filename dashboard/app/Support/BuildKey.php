<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\Protocol\V1\PhpExtension;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Support\Protocol\Grammar;

/**
 * The build key (docs/04 §7): a hash of every build-affecting input. Equal
 * keys mean an existing image can be reused instead of rebuilding.
 *
 * Inputs: commit SHA, source (repository, root directory), build settings
 * (builder, overrides, Railpack version), launchroomd's build recipe (its
 * presets and image adjustments, so a release that changes them rebuilds
 * instead of reusing old images), branch override, the PHP extensions
 * added for connected databases (docs/04 §3.1; only when there are any, so
 * existing keys stay valid), and a keyed MAC of the build-scoped variable
 * values (so the key never makes secrets guessable).
 */
final class BuildKey
{
    /**
     * Keys of the variables a build of $service sees (docs/06 §3.3).
     *
     * @return list<string>
     */
    public static function buildScopedKeys(EnvironmentSpec $spec, ServiceSpec $service): array
    {
        $keys = [];

        foreach ([...$service->variables, ...$service->connectionVariables] as $variable) {
            if ($variable->exposure->includesBuild()) {
                $keys[] = $variable->key;
            }
        }

        foreach ($service->sharedVariableIds as $id) {
            $variable = $spec->sharedVariables[$id] ?? null;

            if ($variable !== null && $variable->exposure->includesBuild()) {
                $keys[] = $variable->key;
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * @param  list<array<mixed>>  $securityPatches  the deployment's security patches (D140); part of the key only when non-empty
     */
    public static function compute(ServiceSpec $service, ?string $commitSha, string $buildSecretsMac, array $securityPatches = []): string
    {
        return hash('sha256', CanonicalJson::encode([
            'v' => 1,
            'commit' => $commitSha,
            'source' => $service->source,
            'build' => $service->build->toArray(),
            'branch' => $service->branchOverride,
            'secrets' => $buildSecretsMac,
            'recipe' => Grammar::BUILD_RECIPE,
            ...($service->phpExtensions === [] ? [] : ['phpExtensions' => array_map(static fn (PhpExtension $extension): array => $extension->toArray(), $service->phpExtensions)]),
            ...($securityPatches === [] ? [] : ['securityPatches' => $securityPatches]),
        ]));
    }
}
