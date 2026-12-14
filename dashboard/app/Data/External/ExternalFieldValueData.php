<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Data;

/**
 * One field of an external service in this environment (D159): its
 * value when it isn't a secret, else only whether it is set.
 */
final class ExternalFieldValueData extends Data
{
    public function __construct(
        public ExternalFieldData $field,
        /** Non-secret fields only; secrets are never sent to a page. */
        public ?string $value,
        public bool $set,
    ) {}
}
