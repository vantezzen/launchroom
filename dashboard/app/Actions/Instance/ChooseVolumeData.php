<?php

declare(strict_types=1);

namespace App\Actions\Instance;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Specs\ServiceSpec;
use App\Enums\AuditAction;
use App\Enums\HoldKind;
use App\Enums\Storage\VolumeCopyReason;
use App\Exceptions\DomainRuleViolation;
use App\Models\Placement;
use App\Models\Storage\VolumeDoubt;
use App\Models\Volume;
use App\Services\Deployments\Placer;
use App\Services\Holds\Holds;
use App\Services\Holds\VolumeDoubtHolds;
use App\Services\Storage\VolumePlaces;
use Illuminate\Support\Facades\DB;

/**
 * The answer to a {@see VolumeDoubt}: which data of the volume is current.
 * Everything else stays where it is as an old copy, and the service starts.
 */
final readonly class ChooseVolumeData
{
    public function __construct(
        private Placer $placer,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  string|null  $doubt  the found data's id; null keeps what the records say
     */
    public function handle(Volume $volume, ?string $doubt, AuditActor $actor): void
    {
        DB::transaction(function () use ($volume, $doubt, $actor): void {
            $volume = Volume::query()->whereKey($volume->id)->with('serviceInstance.service')->lockForUpdate()->firstOrFail();
            $doubts = VolumeDoubt::query()->where('volume_id', $volume->id)->orderBy('id')->lockForUpdate()->get();

            if ($doubts->isEmpty()) {
                throw DomainRuleViolation::conflict('This was answered already.');
            }

            $picked = $doubt === null ? null : $doubts->firstWhere('public_id', $doubt);

            if ($doubt !== null && ! $picked instanceof VolumeDoubt) {
                throw DomainRuleViolation::on('doubt', 'That data isn’t there any more. Reload the page.');
            }

            $before = ['server' => $volume->server_id, 'name' => $volume->dockerName(), 'storage' => $volume->storage_id];

            if ($picked instanceof VolumeDoubt) {
                VolumePlaces::back($volume, $picked->server_id, $picked->storage_id, $picked->docker_name);

                if ($before['server'] !== null) {
                    VolumePlaces::remember($volume, $before['server'], $before['name'], $before['storage'], VolumeCopyReason::Moved, $volume->size_bytes);
                }

                if ($before['server'] !== $picked->server_id) {
                    $this->placeOn($volume, $before['server'], $picked->server_id);
                }
            }

            foreach ($doubts as $other) {
                if ($other->id !== $picked?->id) {
                    VolumePlaces::remember($volume, $other->server_id, $other->docker_name, $other->storage_id, VolumeCopyReason::Moved, $other->size_bytes);
                }
            }

            VolumeDoubt::query()->whereKey($doubts->modelKeys())->delete();
            Holds::changed(HoldKind::VolumeDoubt, VolumeDoubtHolds::heldBy($volume->id, $volume->service_instance_id), array_values(array_filter([$before['server'], $volume->server_id])));
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::RecoveryDataChosen,
                actor: $actor,
                teamId: $volume->team_id,
                subjectType: 'service',
                subjectId: $volume->serviceInstance->service->public_id,
                meta: ['volume' => $volume->public_id, 'data' => $volume->dockerName(), 'found' => $picked instanceof VolumeDoubt],
            ));
        });
    }

    /** The data is on another server than the records say: its service runs there. */
    private function placeOn(Volume $volume, ?int $from, int $to): void
    {
        foreach (Placement::query()->where('service_instance_id', $volume->service_instance_id)->where('server_id', $from)->with('deployment.revision')->get() as $placement) {
            $spec = $placement->deployment->revision?->spec->service($volume->serviceInstance->service->public_id);

            if ($spec instanceof ServiceSpec) {
                $placement->delete();
                $this->placer->createPlacement($placement->deployment, $spec, $placement->slot, $to);
            }
        }
    }
}
