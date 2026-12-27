<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/** One volume's folder on a storage (`launchroom/<name>`), as its marker lists it (D170). */
final class StorageMarkerVolume extends Data
{
    public function __construct(
        #[PublicIdOf('vol')]
        public string $volume,
        #[Regex(Grammar::HOST_NAME)]
        public string $name,
    ) {}
}
