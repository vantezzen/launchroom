<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Imports\PlannedLiteral;
use App\Data\Imports\PlannedProject;
use App\Data\Services\ConfigFile;
use LogicException;

/**
 * Puts the values back into a planned project's blueprint right before
 * ApplyBlueprint (docs/25 §7). The result holds secrets: apply it, never
 * store, log or return it.
 */
final class PlanMaterializer
{
    /**
     * @throws LogicException when a literal's value is missing from the vault
     */
    public static function blueprint(PlannedProject $project, SealedValues $values): ProjectBlueprint
    {
        $byTarget = [];

        foreach ($project->literals as $literal) {
            $value = $values->reveal($literal->valueRef) ?? throw new LogicException("The value of {$literal->name} is missing.");
            $byTarget[($literal->service ?? '').'|'.$literal->kind.'|'.$literal->name.'|'.(int) $literal->previews] = $value;
        }

        $blueprint = $project->blueprint;

        return new ProjectBlueprint(
            name: $blueprint->name,
            services: array_map(static function (BlueprintService $service) use ($byTarget): BlueprintService {
                $copy = clone $service;
                $copy->variables = self::variables($byTarget, $service->key, $service->variables);
                $copy->files = array_map(
                    static fn (ConfigFile $file): ConfigFile => isset($byTarget[$service->key.'|'.PlannedLiteral::FILE.'|'.$file->path.'|0'])
                        ? new ConfigFile($file->path, $byTarget[$service->key.'|'.PlannedLiteral::FILE.'|'.$file->path.'|0'])
                        : $file,
                    $service->files,
                );

                return $copy;
            }, $blueprint->services),
            sharedVariables: self::variables($byTarget, null, $blueprint->sharedVariables),
            version: $blueprint->version,
        );
    }

    /**
     * @param  array<string, string>  $byTarget
     * @param  list<BlueprintVariable>  $variables
     * @return list<BlueprintVariable>
     */
    private static function variables(array $byTarget, ?string $service, array $variables): array
    {
        return array_map(static function (BlueprintVariable $variable) use ($service, $byTarget): BlueprintVariable {
            $value = $byTarget[($service ?? '').'|'.PlannedLiteral::VARIABLE.'|'.$variable->key.'|'.(int) $variable->previews] ?? null;

            return $value === null ? $variable : new BlueprintVariable($variable->key, $value, $variable->secret, $variable->previews);
        }, $variables);
    }
}
