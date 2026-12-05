<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\PlannedVolumeItem;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Transfers\ImportRunStatus as DataImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataImportRun;
use App\Models\Volume;
use App\Support\Imports\ItemFlow;
use Carbon\CarbonImmutable;

/**
 * One step of a volume item (docs/25 §4.4): no platform hands out volume
 * contents, so the volume is created empty with its project. Answered
 * "Start empty", it is done; answered "Upload", it waits after the deploy
 * (the volume then has its server) for the user's archive through the
 * service's Data tab (D55 volume import) and is done once that import
 * succeeded.
 */
final readonly class AdvanceVolumeItem
{
    public function handle(ImportRun $run, ImportRunItem $item): bool
    {
        if ($item->status->isSettled()) {
            return false;
        }

        $planned = $this->planned($run, $item);
        $project = $run->items->firstWhere('key', $item->project_key);

        if (! $planned instanceof PlannedVolumeItem || ! $project instanceof ImportRunItem) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'This volume isn’t in the plan anymore.');
        }

        if (in_array($project->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped with its project.');
        }

        $question = $run->plan?->question($planned->question);

        if ($question !== null && ! $question->isSettled()) {
            $changed = $item->state->question !== $question->id;
            $item->state = $item->state->changed(['question' => $question->id]);

            return ItemFlow::to($item, ImportItemStatus::Waiting, $question->title) || $changed;
        }

        if ($question?->choice() !== NeedsYouChoice::Upload) {
            ItemFlow::through($item, ImportItemStep::Filled);
            ItemFlow::to($item, ImportItemStatus::Done, 'Starts empty.');
            $item->save();

            return true;
        }

        if ($project->status !== ImportItemStatus::Done) {
            return ItemFlow::to($item, ImportItemStatus::Pending, 'Waits for the first deploy, which creates the volume.');
        }

        $volume = $this->volume($project, $planned);

        if (! $volume instanceof Volume) {
            return ItemFlow::to($item, ImportItemStatus::Failed, "The volume at {$planned->mountPath} was removed.");
        }

        $since = $item->state->waitingSince ?? CarbonImmutable::now()->toIso8601ZuluString();
        $changed = $item->state->waitingSince === null;
        $item->state = $item->state->changed(['waitingSince' => $since, 'question' => null]);
        $import = DataImportRun::query()->where('volume_id', $volume->id)->where('created_at', '>=', CarbonImmutable::parse($since))->latest('id')->first();

        if ($import instanceof DataImportRun && $import->status === DataImportRunStatus::Succeeded) {
            $item->data_import_run_id = $import->id;
            ItemFlow::through($item, ImportItemStep::Filled);
            ItemFlow::to($item, ImportItemStatus::Done, 'Filled from your archive.');
            $item->save();

            return true;
        }

        if ($import instanceof DataImportRun && ! $import->status->isTerminal()) {
            ItemFlow::through($item, ImportItemStep::Fill);
            $changed = ItemFlow::to($item, ImportItemStatus::Running, 'Copying your archive into the volume.') || $changed;
        } else {
            $changed = ItemFlow::to($item, ImportItemStatus::Waiting, $import instanceof DataImportRun
                ? 'The archive’s import failed: '.($import->error ?? 'see the service’s Data tab.').' Upload again.'
                : "Upload an archive of {$planned->mountPath} on the service’s Data tab.") || $changed;
        }

        $item->save();

        return $changed;
    }

    private function planned(ImportRun $run, ImportRunItem $item): ?PlannedVolumeItem
    {
        foreach ($run->plan->volumes ?? [] as $volume) {
            if ($volume->key === $item->key) {
                return $volume;
            }
        }

        return null;
    }

    private function volume(ImportRunItem $project, PlannedVolumeItem $planned): ?Volume
    {
        $serviceId = $project->state->services[$planned->service] ?? null;
        $instance = $serviceId === null ? null : ServiceInstance::query()->where('environment_id', $project->state->environmentId)->where('service_id', $serviceId)->first();

        return $instance === null ? null : Volume::query()
            ->where('service_instance_id', $instance->id)
            ->where('mount_path', $planned->mountPath)
            ->whereNull('removed_at')
            ->first();
    }
}
