<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/** `launchroom/<name>` on a storage with its size (D170). */
final class StorageFolder extends Data
{
    public function __construct(
        #[Regex(Grammar::HOST_NAME)]
        public string $name,
        #[PublicIdOf('vol')]
        public ?string $volume = null,
        #[Min(0)]
        public ?int $sizeMb = null,
        /** The newest modification time in the folder, found while it was measured. */
        #[Regex(Report::TIME_PATTERN)]
        public ?string $lastChangedAt = null,
    ) {}
}
