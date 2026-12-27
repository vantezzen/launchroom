<?php

declare(strict_types=1);

namespace App\Data\Instance;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** POST recovery/data/{volume}: which data of the volume is current (D170). */
final class ChooseVolumeDataInput extends Data
{
    public function __construct(
        /** The found data's id; null keeps the place the records name. */
        #[Max(40)]
        public ?string $doubt = null,
    ) {}
}
