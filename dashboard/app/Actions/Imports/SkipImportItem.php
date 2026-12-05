<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\Inputs\SkipImportItemData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Imports\AdvanceImportRunsJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use Illuminate\Support\Facades\DB;

/**
 * Skips an import item (docs/25 §6.2). A database's apps then deploy
 * against an empty database, so that needs a confirmation; skipping a
 * project or environment skips what belongs to it. A running step is
 * never cut off.
 */
final readonly class SkipImportItem
{
    public const string DATABASE_WARNING = 'Its apps then start with an empty database. You can import the data later on the database’s Data tab.';

    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ImportRunItem $item, SkipImportItemData $data, AuditActor $actor): ImportRunItem
    {
        return DB::transaction(function () use ($item, $data, $actor): ImportRunItem {
            $run = ImportRun::query()->whereKey($item->import_run_id)->lockForUpdate()->firstOrFail();
            $locked = ImportRunItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if (! $run->status->isAdvancing() && $run->status !== ImportRunStatus::FinishedWithIssues) {
                throw DomainRuleViolation::conflict('This import has ended.');
            }

            if (! $locked->status->canTransitionTo(ImportItemStatus::Skipped)) {
                throw DomainRuleViolation::conflict($locked->status === ImportItemStatus::Running ? 'It is running. Skip it if it fails, or cancel the import.' : 'This item has finished.');
            }

            if ($locked->kind === ImportItemKind::Database && ! $data->confirmed) {
                throw DomainRuleViolation::on('confirmed', self::DATABASE_WARNING);
            }

            $locked->daemon_task_id = null;
            $locked->transitionTo(ImportItemStatus::Skipped, 'Skipped.');

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportItemSkipped,
                actor: $actor,
                teamId: $run->team_id,
                subjectType: 'import',
                subjectId: $run->public_id,
                meta: ['item' => $locked->public_id, 'kind' => $locked->kind->value],
            ));

            ImportChanged::about($run);
            dispatch(new AdvanceImportRunsJob($run->id));

            return $locked;
        });
    }
}
