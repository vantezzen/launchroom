<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\ServiceKind;
use Spatie\LaravelData\Data;

/** GET storage-choices (D170): for which kind of service. */
final class StorageChoicesQuery extends Data
{
    public function __construct(
        public ServiceKind $kind,
    ) {}
}
