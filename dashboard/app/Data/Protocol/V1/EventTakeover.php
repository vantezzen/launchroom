<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Enums\Storage\TakeoverWay;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/** Who took a database over that a server stopped (docs/03 §14.8). */
final class EventTakeover extends Data
{
    public function __construct(
        #[PublicIdOf('vol')]
        public string $volume,
        #[PublicIdOf('srv')]
        public string $by,
        #[Min(1)]
        public int $epoch,
        public TakeoverWay $way,
    ) {}
}
