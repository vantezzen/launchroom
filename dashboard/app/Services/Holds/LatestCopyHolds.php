<?php

declare(strict_types=1);

namespace App\Services\Holds;

use App\Data\Holds\Hold;
use App\Enums\HoldKind;
use App\Enums\Imports\ImportItemKind;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;

/**
 * Services held while Copy latest data replaces an imported database's
 * data (docs/25 §6.5): the launchroom apps that use the database stop
 * before the replace starts and start again once it ended, like a D55
 * import with "stop the apps" ({@see ImportHolds}).
 */
final class LatestCopyHolds implements HoldSource
{
    public static function active(): array
    {
        $items = ImportRunItem::query()
            ->where('kind', ImportItemKind::Database->value)
            ->where('state->copyAgain', true)
            ->whereNotNull('state->databaseInstanceId')
            ->orderBy('id')
            ->get();

        $holds = [];

        foreach ($items as $item) {
            $database = self::database($item);

            if ($database instanceof ServiceInstance) {
                $holds[] = new Hold(HoldKind::Import, Holds::dependentsOf($database), "{$database->service->name} gets the latest data from the old platform", 'the copy');
            }
        }

        return $holds;
    }

    /**
     * The instances a copy holds: the dependents of its database.
     *
     * @return list<int>
     */
    public static function heldBy(ImportRunItem $item): array
    {
        $database = self::database($item);

        return $database instanceof ServiceInstance ? Holds::dependentsOf($database) : [];
    }

    public static function database(ImportRunItem $item): ?ServiceInstance
    {
        return $item->state->databaseInstanceId === null ? null : ServiceInstance::query()
            ->whereKey($item->state->databaseInstanceId)
            ->with('service')
            ->first();
    }
}
