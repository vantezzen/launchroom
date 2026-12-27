<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\FoundDiskAction;
use App\Models\Storage\Storage;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * POST servers/{server}/storage (D170): use a found disk for service data.
 * `confirmName` is the disk's name as shown ("sdb"), required to format it.
 * `temporaryAck`: the user said it isn't a disk the provider empties.
 */
final class AddStorageInput extends Data
{
    public function __construct(
        public FoundDiskAction $action,
        #[Max(Storage::NAME_LENGTH)]
        public string $name,
        public FoundDiskRef $found,
        #[Max(64)]
        public ?string $confirmName = null,
        public bool $temporaryAck = false,
    ) {}
}
