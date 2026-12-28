<?php

declare(strict_types=1);

namespace App\Support\Changes;

use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;

/**
 * What differs for one service between two configurations: its own items of
 * a SpecDiff and the shared variables it uses, which belong to no service
 * there (docs/04 §8: the rollback, redeploy and undo dialogs).
 */
final class ServiceChanges
{
    /**
     * @return list<ChangeItem>
     */
    public static function between(EnvironmentSpec $base, EnvironmentSpec $current, string $service): array
    {
        $shared = [...self::sharedUsedBy($base, $service), ...self::sharedUsedBy($current, $service)];

        return array_values(array_filter(
            SpecDiff::between($base, $current)->items,
            static fn (ChangeItem $item): bool => $item->serviceId === $service || isset($shared[$item->path]),
        ));
    }

    /**
     * @return array<string, true> paths of the shared variables the service opted into or refers to
     */
    private static function sharedUsedBy(EnvironmentSpec $spec, string $id): array
    {
        $service = $spec->service($id);

        if (! $service instanceof ServiceSpec) {
            return [];
        }

        $keys = [];

        foreach ($spec->variablesInPrecedence($service) as $variable) {
            foreach ($variable->references as $reference) {
                if (str_starts_with($reference, 'shared.')) {
                    $keys[substr($reference, strlen('shared.'))] = true;
                }
            }
        }

        $used = array_filter($spec->sharedVariables, static fn (VariableSpec $variable, string $id): bool => in_array($id, $service->sharedVariableIds, true) || isset($keys[$variable->key]), ARRAY_FILTER_USE_BOTH);

        return array_fill_keys(array_map(static fn (string $id): string => 'sharedVariables.'.$id, array_keys($used)), true);
    }
}
