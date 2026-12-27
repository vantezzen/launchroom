<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Storage\VolumeCopyStatus;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** An old copy of a service's data (D170). */
final class StorageCopyData extends Data
{
    public function __construct(
        public string $id,
        /** "postgres in Shop / production". */
        public string $label,
        public ?int $bytes,
        public VolumeCopyReason $reason,
        public VolumeCopyStatus $status,
        public ?CarbonInterface $createdAt,
        /** "server-1’s built-in disk" or the storage's name. */
        public string $place,
        /** Why the server hasn't deleted it yet. */
        public ?string $message,
        /** Its move isn't over, so it is the way back. */
        public bool $needed,
        /** Why the place its service uses now can't be read: then this may be all that is left. */
        public ?string $lost,
    ) {}
}
