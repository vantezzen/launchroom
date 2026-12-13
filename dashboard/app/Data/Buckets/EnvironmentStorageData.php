<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\EnvironmentKind;
use Spatie\LaravelData\Data;

/** Where the files live in another lasting environment of the project, for the one-line overview (D150). */
final class EnvironmentStorageData extends Data
{
    public function __construct(
        public string $name,
        public EnvironmentKind $kind,
        public BucketStorageData $storage,
    ) {}
}
