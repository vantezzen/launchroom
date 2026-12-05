<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Models\Imports\ImportRunItem;

/**
 * Moves an import item to a status or step through the transition tables
 * only (ImportItemStatus, ImportItemStep), taking the steps in between
 * (pending → running → done) and touching the row only when something
 * changes. Every method returns whether it did; the caller saves.
 */
final class ItemFlow
{
    public static function to(ImportRunItem $item, ImportItemStatus $status, ?string $message = null): bool
    {
        if ($item->status === $status) {
            if ($item->message === $message) {
                return false;
            }

            $item->message = $message;

            return true;
        }

        if (! $item->status->canTransitionTo($status)) {
            $via = match (true) {
                in_array($status, [ImportItemStatus::Done, ImportItemStatus::Failed], true) && $item->status->canTransitionTo(ImportItemStatus::Running) => ImportItemStatus::Running,
                $status === ImportItemStatus::Skipped && $item->status === ImportItemStatus::Running => ImportItemStatus::Waiting,
                default => null,
            };

            if ($via === null) {
                return false;
            }

            $item->transitionTo($via);
        }

        $item->transitionTo($status, $message);

        return true;
    }

    /** Takes the steps up to $step one by one (each only leads to the next). */
    public static function through(ImportRunItem $item, ImportItemStep $step): bool
    {
        $steps = $item->kind->steps();
        $target = array_search($step, $steps, true);
        $current = array_search($item->step, $steps, true);

        if ($target === false || $current === false || $target <= $current) {
            return false;
        }

        for ($i = $current + 1; $i <= $target; $i++) {
            $item->step->assertCanTransitionTo($steps[$i]);
            $item->step = $steps[$i];
        }

        return true;
    }

    public static function reached(ImportRunItem $item, ImportItemStep $step): bool
    {
        $steps = $item->kind->steps();

        return array_search($item->step, $steps, true) >= array_search($step, $steps, true);
    }
}
