<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DeviceData;
use App\Enums\ServiceKind;
use Spatie\LaravelData\Data;

/** GET services/{serviceInstance}/storage-plan: everything the move dialog shows (D170). */
final class ServiceStoragePlanData extends Data
{
    /**
     * @param  list<ServiceDataPlaceData>  $data
     * @param  list<StorageTargetData>  $targets
     * @param  list<string>  $heldServices  others that stop with it because they use the same data
     */
    public function __construct(
        public string $instanceId,
        public string $service,
        public ServiceKind $kind,
        public ?string $server,
        public ?DeviceData $device,
        public array $data,
        public array $targets,
        /** Why no move can start now. */
        public ?string $blocked,
        /** The first copy, while the service runs; null when nothing says. */
        public ?int $copySeconds,
        /** The service is stopped for about this long at the end when it writes little. */
        public ?int $downtimeSeconds,
        /** A database that writes a lot can be stopped this long; null for other services. */
        public ?int $longestDowntimeSeconds,
        /** Above this the move asks again before it stops the service. */
        public int $asksAfterSeconds,
        public array $heldServices,
        /** May set up another disk of the server from here. */
        public bool $canAddStorage,
    ) {}
}
