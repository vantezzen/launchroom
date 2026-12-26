<?php

declare(strict_types=1);

namespace App\Data\Systems;

use App\Enums\StatusTone;
use Spatie\LaravelData\Data;

/**
 * One calm line about a server in the Handled for you view (D167): "Gets
 * its full CPU." (D168 fills it), with an icon in its tone and an optional
 * link.
 */
final class HandledLineData extends Data
{
    public function __construct(
        public StatusTone $tone,
        public string $text,
        public ?string $href = null,
    ) {}
}
