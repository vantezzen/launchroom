<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Servers\DeviceData;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StorageStepData;
use App\Data\Storage\StorageStepRowData;
use App\Data\Storage\StorageStepServiceData;
use App\Enums\DaemonFeature;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StorageSizeSource;
use App\Enums\Storage\StorageType;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Queries\ServerReplacementPlan;
use App\Queries\ServicesOnServer;
use App\Services\Moves\MovePlanner;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageStep;
use App\Services\Storage\StorageStepResult;
use App\Services\Storage\VolumePlaces;
use App\Support\Canvas\ServiceGlyph;
use Illuminate\Database\Eloquent\Collection;

/** The Storage step as the wizards show it (D170). Their actions plan again when they start. */
final readonly class StorageSteps
{
    public function __construct(
        private StorageStep $step,
        private ServerReplacementPlan $replacements,
        private MovePlanner $moves,
    ) {}

    /**
     * @param  array<string, string>  $choices
     * @param  list<string>|null  $restore  null: every service that has a backup
     */
    public function replace(Server $old, Server $new, array $choices, ?array $restore, User $user): StorageStepData
    {
        $plan = $this->replacements->for($old, $new);
        $restore ??= ServerReplacementPlan::restorable($plan);
        $instances = array_values(array_map(static fn (array $entry): ServiceInstance => $entry['instance'], array_filter($plan, static fn (array $entry): bool => $entry['stateful'])));

        return $this->data($old, $new, $this->step->plan($old, $new, StoragePlanPurpose::ReplaceServer, $instances, ServerReplacementPlan::sizes($plan, $restore), $choices), true, $user);
    }

    /**
     * @param  array<string, string>  $choices
     */
    public function move(Server $source, Server $target, array $choices, User $user, bool $controlPlane = false): StorageStepData
    {
        // The dashboard's server is retired at the end, so nothing can stay on it.
        return $this->data($source, $target, $this->moves->places($source, $target, $choices), ! $controlPlane, $user);
    }

    private function data(Server $old, Server $new, StorageStepResult $step, bool $canLeaveOut, User $user): StorageStepData
    {
        $rows = [];
        Collection::make($step->instances)->loadMissing('activeDeployment');

        foreach ($step->volumes as $volume) {
            $key = VolumePlaces::key($volume);
            $rows[$key] ??= ['name' => $volume->storage->name ?? "{$old->name}’s built-in disk", 'type' => match (true) {
                $volume->storage === null => StorageType::Own,
                $volume->storage->isNetwork() => StorageType::Network,
                default => StorageType::Disk,
            }, 'disk' => $volume->storage?->kind === StorageKind::Disk && ! $volume->storage->isShared(), 'services' => []];
            $rows[$key]['services'][$volume->service_instance_id][] = $volume;
        }

        uksort($rows, static fn (string $a, string $b): int => ($a === StoragePlaceData::OWN) <=> ($b === StoragePlaceData::OWN));

        return new StorageStepData(
            shown: $step->shown && $rows !== [],
            server: $new->name,
            device: DeviceData::fromServer($new),
            from: DeviceData::fromServer($old),
            rows: array_map(static fn (string $key, array $row): StorageStepRowData => new StorageStepRowData(
                $key,
                $row['name'],
                $row['type'],
                array_values(array_map(static fn (array $volumes): StorageStepServiceData => self::service($step, $step->instances[$volumes[0]->service_instance_id], $volumes), $row['services'])),
                $canLeaveOut && $row['disk'] && $new->supportsDaemonFeature(DaemonFeature::StorageClaims),
            ), array_keys($rows), $rows),
            places: $step->plan->places,
            ok: $step->plan->ok,
            warnings: $step->plan->warningTexts(),
            needsConfirmation: $step->plan->needsConfirmation,
            canLeaveOut: $canLeaveOut,
            canAddStorage: DeclaredStorages::supported($new) && $user->hasTeamPermission($new->team_id, Permission::ManageServers),
            offWarning: $step->bring !== [] && $old->status !== ServerStatus::Online ? "If {$old->name} is still running with this disk, both servers write to it and the data is destroyed." : null,
        );
    }

    /**
     * @param  non-empty-list<Volume>  $volumes  in the same old place
     */
    private static function service(StorageStepResult $step, ServiceInstance $instance, array $volumes): StorageStepServiceData
    {
        $bytes = 0;
        $empty = true;
        $refusal = null;

        foreach ($volumes as $volume) {
            $item = $step->item($volume);
            $bytes = ! $item instanceof StoragePlanItemData || $bytes === null || ($item->bytes === null && $item->source !== StorageSizeSource::Empty) ? null : $bytes + ($item->bytes ?? 0);
            $empty = $empty && $item?->source === StorageSizeSource::Empty;
            $refusal ??= $item?->refusal instanceof StoragePlanRefusal ? $item->refusalText : null;
        }

        return new StorageStepServiceData(
            id: $instance->public_id,
            name: ServicesOnServer::label($instance),
            logo: ServiceGlyph::forInstance($instance),
            volumes: array_map(static fn ($volume): string => $volume->public_id, $volumes),
            bytes: $bytes,
            empty: $empty,
            place: match (true) {
                $step->brings($volumes[0]) => StorageStep::BRING,
                $step->leavesOut($instance) => StorageStep::LATER,
                default => $step->place($volumes[0]),
            },
            refusal: $refusal,
        );
    }
}
