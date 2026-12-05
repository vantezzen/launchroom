<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Services\Imports\ImportVault;

/**
 * What happens once a run ended (finished, with issues, or cancelled;
 * docs/25 §2, §7): the source's token is deleted unless the user keeps the
 * source (no step after discovery needs it: values are sealed in the run's
 * vault), and the end is audited. The inventory and vault stay for 7 days
 * ({@see PurgeImportRuns}).
 */
final readonly class FinishImportRun
{
    public function __construct(
        private ImportVault $vault,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ImportRun $run, ?AuditActor $actor = null): void
    {
        $source = $run->import_source_id === null ? null : ImportSource::query()->whereKey($run->import_source_id)->lockForUpdate()->first();

        if ($source instanceof ImportSource && ! $source->keep && $source->hasToken() && ! $this->usedElsewhere($run, $source)) {
            $this->vault->forgetToken($source);
            $source->save();
        }

        $items = $run->items;

        $this->audit->handle(new AuditEntryData(
            action: $run->status === ImportRunStatus::Cancelled ? AuditAction::ImportCancelled : AuditAction::ImportFinished,
            actor: $actor ?? AuditActor::system(),
            teamId: $run->team_id,
            subjectType: 'import',
            subjectId: $run->public_id,
            meta: [
                'outcome' => $run->status->value,
                'projects' => $items->filter(static fn ($item): bool => $item->kind === ImportItemKind::Project && $item->status === ImportItemStatus::Done)->count(),
                'failed' => $items->filter(static fn ($item): bool => $item->status === ImportItemStatus::Failed)->count(),
                'skipped' => $items->filter(static fn ($item): bool => $item->status === ImportItemStatus::Skipped)->count(),
                'tokenKept' => $source instanceof ImportSource && $source->keep,
            ],
        ));
    }

    /** Another open run of the source still reads or plans with it. */
    private function usedElsewhere(ImportRun $run, ImportSource $source): bool
    {
        return ImportRun::query()
            ->where('import_source_id', $source->id)
            ->whereKeyNot($run->id)
            ->whereIn('status', array_map(static fn (ImportRunStatus $status): string => $status->value, [ImportRunStatus::Discovering, ImportRunStatus::Planning]))
            ->exists();
    }
}
