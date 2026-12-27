<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageStatus;
use Spatie\LaravelData\Data;

/** How the setup of a network storage goes, for the dialog that started it (D170). */
final class NetworkSetupData extends Data
{
    public function __construct(
        public string $id,
        public StorageStatus $status,
        public string $href,
        /** A StorageSetupRefusal, or `failed`. */
        public ?string $reason,
        public ?string $message,
        /** What it found there, for the question about a public address. */
        public ?string $address,
        public ?string $publicIp,
        public bool $firewallOff,
        /** The storage of the team this folder already is. */
        public ?string $joinId,
        public ?string $joinName,
        /** The data of a storage nobody uses any more is there. */
        public bool $canAdopt,
    ) {}
}
