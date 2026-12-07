<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A server of the team as the fit check sees it (docs/25 §3.7): free
 * memory as the scheduler measures it (the template room, D72), free disk
 * and its platform. Built outside the planner, which never reads the database.
 */
final class ImportServerData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public ?int $freeMemoryMb = null,
        public ?int $freeDiskMb = null,
        /** `linux/amd64` or `linux/arm64`; null when unknown. */
        public ?string $platform = null,
        /** The address it reaches the internet from (IPv4 first), for a source's IP allow list. */
        public ?string $publicIp = null,
        /** It copies databases of another platform on it through its import relay (D142). */
        public bool $importRelay = false,
        /** It copies volumes of another platform on it (D142). */
        public bool $foreignVolumeCopy = false,
    ) {}
}
