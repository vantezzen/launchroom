<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Enums\HoldKind;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\NeedsYouChoice;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Queries\Imports\ImportSlots;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Holds\Holds;
use App\Services\Holds\LatestCopyHolds;
use App\Services\Imports\ImportDatabaseLogins;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Copy latest data (docs/25 §6.5): once the user stopped the app at the
 * source, a copied database's data is copied again with replace, so
 * nothing written there since the first copy is lost when the domain
 * moves. The launchroom apps that use the database are held (they stop)
 * from here until the copy ended ({@see LatestCopyHolds}); the copy itself
 * starts once they stopped ({@see FollowLatestCopies}).
 */
final readonly class CopyLatestData
{
    public function __construct(
        private ImportSlots $slots,
        private ImportDatabaseLogins $logins,
    ) {}

    public function handle(ImportRunItem $item): ImportRunItem
    {
        // A source whose logins expire (Supabase) opens a fresh one first, outside the lock.
        $run = ImportRun::query()->with('source')->find($item->import_run_id);
        $planned = $run?->plan?->dataItem($item->key);

        if ($run instanceof ImportRun && $planned instanceof PlannedDataItem && $planned->profile !== null && $item->status === ImportItemStatus::Done && ! $item->state->copyAgain) {
            $this->logins->open($run, $planned);
        }

        return DB::transaction(function () use ($item): ImportRunItem {
            $locked = ImportRunItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $run = ImportRun::query()->whereKey($locked->import_run_id)->firstOrFail();
            $planned = $run->plan?->dataItem($locked->key);

            if ($locked->kind !== ImportItemKind::Database || ! $planned instanceof PlannedDataItem || $locked->status !== ImportItemStatus::Done || ! $this->copiedFromSource($run, $planned)) {
                throw DomainRuleViolation::conflict('Only data launchroom copied from the old platform can be copied again.');
            }

            if ($locked->state->copyAgain) {
                throw DomainRuleViolation::conflict('The latest data is being copied already.');
            }

            if ($run->purged_at !== null) {
                throw DomainRuleViolation::conflict('What launchroom read from the old platform was deleted 7 days after the import. Import the data on the service’s Data tab instead.');
            }

            $owner = ImportRunItem::query()->where('import_run_id', $run->id)->where('key', $locked->depends_on[0] ?? $locked->project_key)->first();
            $serviceId = $owner instanceof ImportRunItem ? ($owner->state->services[$planned->service] ?? null) : null;
            $instance = $owner instanceof ImportRunItem && $serviceId !== null
                ? ServiceInstance::query()->where('environment_id', $owner->state->environmentId)->where('service_id', $serviceId)->first()
                : null;
            $placement = $instance instanceof ServiceInstance ? DatabaseWorkloads::servingPlacement($instance) : null;

            if (! $placement instanceof Placement) {
                throw DomainRuleViolation::conflict('The database isn’t running. Start it, then copy again.');
            }

            if ($this->slots->copying($placement->server_id, $locked->id)) {
                throw DomainRuleViolation::conflict("Another copy runs on {$placement->server->name}. Try again when it finished.");
            }

            $locked->state = $locked->state->changed([
                'serverId' => $placement->server_id,
                'task' => null,
                'copyAgain' => true,
                'databaseInstanceId' => $instance->id,
                'holdingSince' => CarbonImmutable::now()->toIso8601ZuluString(),
            ]);
            $locked->message = 'Stopping the apps that use it.';
            $locked->save();
            $held = LatestCopyHolds::heldBy($locked);
            DB::afterCommit(static fn () => Holds::changed(HoldKind::Import, $held));
            ImportChanged::about($run);

            return $locked;
        });
    }

    private function copiedFromSource(ImportRun $run, PlannedDataItem $planned): bool
    {
        $choice = $planned->question === null ? null : $run->plan?->question($planned->question)?->choice();

        return in_array($planned->path, [DataPath::SameHost, DataPath::Url, DataPath::BackupFile], true)
            && ! in_array($choice, [NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty], true);
    }
}
