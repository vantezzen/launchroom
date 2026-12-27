<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DeviceData;
use Spatie\LaravelData\Data;

/** The Storage step of Replace server, server moves and recovery (D170, contract §10). */
final class StorageStepData extends Data
{
    /**
     * @param  list<StorageStepRowData>  $rows  one per place on the old server
     * @param  list<StoragePlaceData>  $places  on the new server, with the space left afterwards
     * @param  list<string>  $warnings
     */
    public function __construct(
        /** False: there is nothing to choose and the wizard doesn't show it. */
        public bool $shown,
        public string $server,
        public DeviceData $device,
        /** The server the data comes from. */
        public DeviceData $from,
        public array $rows,
        public array $places,
        public bool $ok,
        public array $warnings,
        public bool $needsConfirmation,
        /** "Leave out for now" is a choice. */
        public bool $canLeaveOut,
        public bool $canAddStorage,
        /** A disk comes along from a server that doesn't answer: someone has to say it is off. */
        public ?string $offWarning = null,
    ) {}
}
