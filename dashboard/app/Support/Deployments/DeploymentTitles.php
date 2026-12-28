<?php

declare(strict_types=1);

namespace App\Support\Deployments;

use App\Data\Specs\ChangeItem;
use App\Enums\ChangeKind;
use App\Support\Changes\ChangeTally;

/**
 * A deployment's title from what changed (D118, docs/08 §12): "First
 * deploy", "GREETING added", "Port changed", "3 variables changed". Applied
 * changes get one; a push keeps its commit message and a redeploy or a
 * rollback says so (features/deployments/format.ts).
 */
final class DeploymentTitles
{
    /** Never longer than the column (deployments.title). */
    private const int MAX = 200;

    /**
     * @param  list<ChangeItem>  $items  the service's applied items (SpecDiff)
     * @param  bool  $first  nothing of the service instance was deployed before
     */
    public static function forChanges(array $items, bool $first): ?string
    {
        if ($first || array_any($items, static fn (ChangeItem $item): bool => self::isNewService($item))) {
            return 'First deploy';
        }

        if ($items === []) {
            return null;
        }

        // A connection brings its variables and drivers along: it is one change.
        if (array_any($items, static fn (ChangeItem $item): bool => str_starts_with($item->path, 'connections.'))) {
            $items = array_values(array_filter($items, static fn (ChangeItem $item): bool => ! str_contains($item->path, '.connectionVariables.') && ! str_ends_with($item->path, '.phpExtensions')));
        }

        if (count($items) === 1) {
            return mb_substr(self::label($items[0]), 0, self::MAX);
        }

        $summary = ChangeTally::summary($items);

        return $summary === null ? null : "{$summary} changed";
    }

    /** `services.{id}` alone; `connections.{id}` belongs to a service that was there before. */
    private static function isNewService(ChangeItem $item): bool
    {
        return $item->kind === ChangeKind::Added && str_starts_with($item->path, 'services.') && substr_count($item->path, '.') === 1;
    }

    /**
     * One item's label without the service ("web: variable GREETING added"
     * → "GREETING added", "web: startCommand" → "Start command changed").
     */
    public static function label(ChangeItem $item): string
    {
        if (str_ends_with($item->path, '.enabled')) {
            return 'Turned on';
        }

        $label = preg_replace('/^[a-z0-9-]+: /', '', $item->label) ?? $item->label;
        $label = preg_replace('/^(?:connection )?variable /', '', $label) ?? $label;

        // A setting's label is its field name ("startCommand", "build dockerfilePath").
        if (preg_match('/^(build )?([a-z][A-Za-z0-9]*)$/', $label, $field) === 1) {
            $words = strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', $field[2]) ?? $field[2]);
            $label = $field[1].$words.' changed';
        }

        return ucfirst($label);
    }
}
