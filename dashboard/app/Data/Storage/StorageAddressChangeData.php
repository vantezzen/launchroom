<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageAddressChangeStatus;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** A network storage getting another address, or the try that failed (D170). */
final class StorageAddressChangeData extends Data
{
    /**
     * @param  list<string>  $waitsFor  services that haven't stopped
     */
    public function __construct(
        public StorageAddressChangeStatus $status,
        public StorageAddressData $to,
        /** The server that looks for it there. */
        public string $server,
        public ?CarbonInterface $since,
        public array $waitsFor,
        /** Something takes longer to stop than it should. */
        public bool $slow,
        public ?string $failure,
        public bool $asksPublic,
        public ?string $foundAddress,
        public ?string $publicIp,
        public bool $firewallOff,
    ) {}
}
