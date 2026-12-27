<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\Servers\DeviceData;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageType;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

final class VolumeData extends Data
{
    /**
     * @param  list<string>  $sharedWith
     */
    public function __construct(
        public string $id,
        public string $mountPath,
        public ?int $sizeBytes,
        public ?string $server,
        /** Generated host-side name (Advanced view only). */
        public string $dockerName,
        /** The server holding it (public id), its device and status, once placed. */
        public ?string $serverId = null,
        public ?DeviceData $serverDevice = null,
        public ?ServerStatus $serverStatus = null,
        /** Removed with the next deploy (the running containers still mount it). */
        public bool $removing = false,
        /** Where the running deployment mounts it, when that differs from $mountPath (a staged move). */
        public ?string $deployedMountPath = null,
        /** Names of other services that mount it too (shared volume, D73). */
        public array $sharedWith = [],
        /** "Back up this volume" (docs/14 §3); databases are backed up as dumps and have no switch. */
        public bool $backupEnabled = true,
        public ?string $backupTurnedOffBy = null,
        public ?CarbonInterface $backupTurnedOffAt = null,
        /** PUT {enabled} (owners/admins; the endpoint authorizes). null for databases. */
        public ?string $backupUrl = null,
        /** Where it is kept (D170): the storage's id, or null on the server's built-in disk. */
        public ?string $storageId = null,
        public ?string $storageName = null,
        public StorageType $storageType = StorageType::Own,
        /** Why its storage can't be used now: "data-disk isn't connected to server-1". */
        public ?string $storageProblem = null,
        /** Its storage can be used by several servers at once. */
        public bool $sharedStorage = false,
        public bool $severalServers = false,
        /** Why `severalServers` can't change now. */
        public ?string $accessRefusal = null,
    ) {}
}
