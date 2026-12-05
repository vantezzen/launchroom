<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Imports\ImportRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use Illuminate\Support\Facades\DB;

/**
 * Disconnects a source (docs/25 §2): its row and token go; runs keep the
 * source's kind and label. Refused while a run still reads from it.
 */
final readonly class RemoveImportSource
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ImportSource $source, AuditActor $actor): void
    {
        DB::transaction(function () use ($source, $actor): void {
            $locked = ImportSource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();

            $reading = ImportRun::query()
                ->where('import_source_id', $locked->id)
                ->where('status', ImportRunStatus::Discovering->value)
                ->whereNull('error')
                ->exists();

            if ($reading) {
                throw DomainRuleViolation::conflict("An import is reading {$locked->label}. Cancel it first.");
            }

            $locked->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ImportSourceRemoved,
                actor: $actor,
                teamId: $locked->team_id,
                subjectType: 'import_source',
                subjectId: $locked->public_id,
                meta: ['kind' => $locked->kind->value],
            ));
        });
    }
}
