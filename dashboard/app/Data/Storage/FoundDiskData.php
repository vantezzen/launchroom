<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\FoundDiskAction;
use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/** A disk or network share of a server that isn't used yet (D170). */
final class FoundDiskData extends Data
{
    public function __construct(
        public FoundDiskRef $ref,
        /** "sdb" or the mount point. */
        public string $name,
        public StorageType $type,
        public int $bytes,
        public ?string $model,
        public ?string $serial,
        /** The filesystem's name, when it has one. */
        public ?string $label,
        public ?string $source,
        public ?string $filesystem,
        public ?string $mountPoint,
        public ?FoundDiskAction $action,
        /** Why it can't be used. */
        public ?string $reason,
        public bool $askTemporary,
        /** Several servers may use it: databases on it wait for the network. */
        public bool $network,
        public string $suggestedName,
        /** The storage it is, when launchroom knows it. */
        public ?string $storage = null,
        public ?string $storageName = null,
        /** The server that has it, or had it last. */
        public ?string $from = null,
        /** How many services keep data on it. */
        public int $services = 0,
        /** A person has to say that the other server is off. */
        public bool $asksOff = false,
        /** The move that is on its way with it. */
        public ?string $move = null,
    ) {}
}
