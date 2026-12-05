<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Models\Imports\ImportRunItem;

/**
 * How many projects a team's imports start or deploy at once (docs/25
 * §6.2, `launchroom.imports.concurrent_projects`), and how many copies run
 * on a server.
 */
final class ImportSlots
{
    private const array BUSY = [ImportItemStep::Prepare, ImportItemStep::Deploy, ImportItemStep::Health];

    /** Project and environment items of the team that start databases or deploy right now. */
    public function busy(int $teamId): int
    {
        return ImportRunItem::query()
            ->where('team_id', $teamId)
            ->where('kind', ImportItemKind::Project->value)
            ->where('status', ImportItemStatus::Running->value)
            ->whereIn('step', array_map(static fn (ImportItemStep $step): string => $step->value, self::BUSY))
            ->count();
    }

    /**
     * A copy of another import item runs on the server (one at a time per
     * server, like its heavy-backup slot).
     */
    public function copying(int $serverId, int $exceptItemId): bool
    {
        return ImportRunItem::query()
            ->where('kind', ImportItemKind::Database->value)
            ->whereKeyNot($exceptItemId)
            ->whereNotNull('daemon_task_id')
            ->where('state->serverId', $serverId)
            ->where('state->task', 'import')
            ->exists();
    }
}
