<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Queries\Imports\ImportDataTarget;
use App\Services\Imports\Readers\OpensDatabaseLogins;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ItemFlow;
use Illuminate\Support\Facades\DB;

/**
 * Fresh database logins for copies whose source hands out logins that
 * expire (Supabase's temporary login role, docs/25 §2.4, §6.2). The source
 * is asked outside the run's lock; the URL goes into the vault ref the
 * frozen plan's copy reads, and the item remembers which step and attempt
 * it is for, so AdvanceDatabaseItem starts the task only with a fresh one.
 */
final readonly class ImportDatabaseLogins
{
    public function __construct(
        private SourceReaderRegistry $readers,
        private ImportVault $vault,
    ) {}

    /** Before a tick: every copy of the run about to start gets its login. */
    public function beforeTick(int $runId): void
    {
        $value = ImportRun::query()->whereKey($runId)->value('source_kind');
        $kind = is_string($value) ? ImportSourceKind::tryFrom($value) : null;

        if (! $kind instanceof ImportSourceKind || ! $this->readers->supports($kind) || ! $this->readers->for($kind) instanceof OpensDatabaseLogins) {
            return;
        }

        $run = ImportRun::query()->with('items', 'source')->find($runId);

        if (! $run instanceof ImportRun || ! $run->status->isAdvancing()) {
            return;
        }

        foreach ($run->items as $item) {
            $planned = $run->plan?->dataItem($item->key);

            if ($item->kind !== ImportItemKind::Database || ! $planned instanceof PlannedDataItem || ! self::needsLogin($run, $item, $planned)) {
                continue;
            }

            try {
                $this->open($run, $planned);
                $failure = null;
            } catch (DomainRuleViolation $e) {
                $failure = $e->getMessage();
            }

            DB::transaction(static function () use ($item, $failure): void {
                $locked = ImportRunItem::query()->whereKey($item->id)->lockForUpdate()->first();

                if (! $locked instanceof ImportRunItem || ! in_array($locked->status, [ImportItemStatus::Pending, ImportItemStatus::Running], true) || $locked->daemon_task_id !== null) {
                    return;
                }

                if ($failure !== null) {
                    ItemFlow::to($locked, ImportItemStatus::Failed, $failure);
                } else {
                    $locked->state = $locked->state->changed(['login' => self::marker($locked)]);
                }

                $locked->save();
            });
        }
    }

    /**
     * A fresh login for one copy (Copy latest data asks before it starts).
     *
     * @throws DomainRuleViolation when the source can't open one now
     */
    public function open(ImportRun $run, PlannedDataItem $planned): void
    {
        $source = $run->source;
        $label = $run->source_label;

        if (! $source instanceof ImportSource || ! $source->hasToken()) {
            throw DomainRuleViolation::conflict("Reconnect {$label} first: every copy opens a fresh database login there, and its token was deleted when the import ended.");
        }

        $reader = $this->readers->supports($source->kind) ? $this->readers->for($source->kind) : null;

        if (! $reader instanceof OpensDatabaseLogins || $planned->urlRef === null) {
            return;
        }

        try {
            $url = $reader->openDatabaseLogin($this->vault->connection($source), $planned->source);
        } catch (SourceReaderFailed $e) {
            throw DomainRuleViolation::conflict($e->getMessage());
        }

        DB::transaction(function () use ($run, $planned, $url): void {
            $locked = ImportRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $values = $this->vault->values($locked);
            $values->put((string) $planned->urlRef, $url);
            $this->vault->storeValues($locked, $values);
            $locked->save();
        });
    }

    /** A copy step of a profile restore that is about to start without a login for this step and attempt. */
    public static function needsLogin(ImportRun $run, ImportRunItem $item, PlannedDataItem $planned): bool
    {
        if ($planned->profile === null || $planned->urlRef === null || ! in_array($item->status, [ImportItemStatus::Pending, ImportItemStatus::Running], true) || $item->daemon_task_id !== null
            || ! in_array($item->step, [ImportItemStep::Reach, ImportItemStep::Copy], true) || $item->state->login === self::marker($item)) {
            return false;
        }

        $owner = ImportDataTarget::owner($run, $item);

        return $owner instanceof ImportRunItem && ItemFlow::reached($owner, ImportItemStep::Ready);
    }

    public static function marker(ImportRunItem $item): string
    {
        return $item->step->value.':'.$item->attempts;
    }
}
