<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Imports\PlannedVolumeItem;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Transfers\DataSubject;
use App\Enums\Transfers\ImportRunStatus as DataImportRunStatus;
use App\Enums\Transfers\ImportSourceKind as TransferSourceKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataImportRun;
use App\Models\User;
use App\Models\Volume;
use App\Services\Transfers\TransferRuns;
use App\Support\Imports\ItemFlow;
use Carbon\CarbonImmutable;

/**
 * One step of a volume item (docs/25 §4.4): no platform hands out volume
 * contents, so the volume is created empty with its project. Answered
 * "Start empty", it is done; answered "Upload", it waits after the deploy
 * (the volume then has its server) for the user's archive through the
 * service's Data tab (D55 volume import) and is done once that import
 * succeeded. Answered "Copy from the server" (D142, the old platform runs
 * on the volume's server), it starts that import itself after the deploy:
 * launchroomd reads the old platform's volume read-only while its
 * containers are stopped. A refusal (a container still runs) fails the
 * item with launchroomd's reason; Retry copies again.
 */
final readonly class AdvanceVolumeItem
{
    public function __construct(
        private TransferRuns $runs,
        private RecordAuditEvent $audit,
    ) {}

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

        $copy = $question?->choice() === NeedsYouChoice::CopyFromServer && $planned->foreignVolume !== null;

        if ($question?->choice() !== NeedsYouChoice::Upload && ! $copy) {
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

        if ($copy) {
            return $this->advanceCopy($run, $item, $volume, (string) $planned->foreignVolume, (string) $planned->server);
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

    /**
     * The copy from the server: started once (its import is the item's
     * data import run), followed until it ends. A failed copy forgets its
     * import, so Retry starts a new one.
     */
    private function advanceCopy(ImportRun $run, ImportRunItem $item, Volume $volume, string $foreign, string $serverId): bool
    {
        $import = $item->data_import_run_id === null ? null : DataImportRun::query()->find($item->data_import_run_id);

        if (! $import instanceof DataImportRun) {
            $started = $this->startCopy($run, $volume, $foreign, $serverId);

            if (is_string($started)) {
                $item->save();

                return ItemFlow::to($item, ImportItemStatus::Failed, $started);
            }

            $item->data_import_run_id = $started->id;
            ItemFlow::through($item, ImportItemStep::Fill);
            ItemFlow::to($item, ImportItemStatus::Running, "Copying {$foreign} from the server.");
            $item->save();

            return true;
        }

        if ($import->status === DataImportRunStatus::Succeeded) {
            ItemFlow::through($item, ImportItemStep::Filled);
            ItemFlow::to($item, ImportItemStatus::Done, "Copied {$foreign} from the server.");
            $item->save();

            return true;
        }

        if ($import->status->isTerminal()) {
            // launchroomd's reason ("… is running. Stop it …"); Retry copies again.
            $item->data_import_run_id = null;
            $item->save();

            return ItemFlow::to($item, ImportItemStatus::Failed, 'The copy from the server failed: '.($import->error ?? 'see the service’s Data tab.'));
        }

        ItemFlow::through($item, ImportItemStep::Fill);
        $changed = ItemFlow::to($item, ImportItemStatus::Running, "Copying {$foreign} from the server.");
        $item->save();

        return $changed;
    }

    /**
     * Starts the copy of the old platform's volume (a D55 volume import
     * from source `same_host`): the service is held while it runs, the new
     * volume is replaced. The import when it started, else why not.
     */
    private function startCopy(ImportRun $run, Volume $volume, string $foreign, string $serverId): DataImportRun|string
    {
        $server = $volume->taskServer();
        $instance = $volume->serviceInstance;

        if (! $server instanceof Server) {
            return 'The volume has no server yet.';
        }

        if ($server->public_id !== $serverId) {
            return "The volume is on {$server->name}, but the old platform runs on another server. Upload an archive of it on the service’s Data tab instead.";
        }

        if (! $server->supportsDaemonFeature(DaemonFeature::ForeignVolumeCopy)) {
            return "Reading the old platform’s volumes isn’t allowed on {$server->name} right now. Run ./launchroom host-inspection on --volumes there, then retry.";
        }

        $user = $run->started_by === null ? null : User::query()->find($run->started_by);
        $import = $this->runs->import($instance, DataSubject::Volume, $volume, null, $foreign, $server->id, true, true, $user, sourceKind: TransferSourceKind::SameHost);

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ImportForeignVolumeCopied,
            actor: $user instanceof User ? AuditActor::user($user) : AuditActor::system(),
            teamId: $run->team_id,
            subjectType: 'import',
            subjectId: $run->public_id,
            meta: ['server' => $server->public_id, 'volume' => $foreign, 'into' => $volume->public_id, 'dataImport' => $import->public_id],
        ));

        return $import;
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
