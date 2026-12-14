<?php

declare(strict_types=1);

namespace App\Data\External;

use App\Enums\External\ExternalPreviewValues;
use Spatie\LaravelData\Data;

final class ExternalPreviewsInput extends Data
{
    public function __construct(
        public ExternalPreviewValues $previews,
    ) {}
}
