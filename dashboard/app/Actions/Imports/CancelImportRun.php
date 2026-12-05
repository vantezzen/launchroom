<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Transfers\EndDatabasePreparation;
use App\Data\Audit\AuditActor;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;
use Illuminate\Support\Facades\DB;

/**
 * Cancels an import (docs/25 §6.2): items that haven't finished stop
 * (a copy already running on a server finishes there, its result is no
 * longer used), databases started alone for a copy stop, and projects it
 * created stay, listed on the run. The source's token goes unless kept.
 */
final readonly class CancelImportRun
{
    public function __construct(
        private FinishImportRun $finish,
        private EndDatabasePreparation $endPreparation,
    ) {}

    public function handle(ImportRun $run, AuditActor $actor): ImportRun
    {
        $prepared = DB::transaction(function () use ($run, $actor): array {
            $locked = ImportRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if (! $locked->status->isOpen()) {
                throw DomainRuleViolation::conflict('This import has ended already.');
            }

            $items = ImportRunItem::query()->where('import_run_id', $locked->id)->orderBy('position')->lockForUpdate()->get();
            $prepared = [];

            foreach ($items as $item) {
                $prepared = [...$prepared, ...$item->state->prepared];

                if (! $item->status->isSettled()) {
                    $item->daemon_task_id = null;
                    $item->transitionTo(ImportItemStatus::Cancelled, 'Cancelled with the import.');
                }
            }

            $locked->setRelation('items', $items);
            $locked->transitionTo(ImportRunStatus::Cancelled);
            $this->finish->handle($locked, $actor);
            ImportChanged::about($locked);

            return array_values(array_unique($prepared));
        });

        foreach (ServiceInstance::query()->whereKey($prepared)->get() as $instance) {
            $this->endPreparation->handle($instance);
        }

        return $run->refresh();
    }
}
