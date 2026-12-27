<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageState;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** One server that uses a storage and what it sees (D170). */
final class StorageServerData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $href,
        public ?StorageState $state,
        public ?CarbonInterface $since,
        public ?string $mountPoint,
        public bool $inUse,
        /** What is wrong and what to do, null while all is well. */
        public ?string $problem,
        public ?string $hint,
        /** The address in use there, of network storage. */
        public ?string $address = null,
        /** It is looking for the storage and doesn't use it yet. */
        public bool $connecting = false,
        /** Why it couldn't connect: a StorageSetupRefusal, or `failed`; the text is `problem`. */
        public ?string $connectFailure = null,
        /** Waits until someone confirms a public address. */
        public bool $asksPublic = false,
        /** launchroom mounts it there, not the server itself. */
        public bool $mounts = false,
        public bool $firewallOff = false,
        /** The address the storage sees the server with. */
        public ?string $publicIp = null,
    ) {}
}
