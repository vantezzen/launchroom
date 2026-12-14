<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One field of an external service's preset (D159), as the forms draw it.
 * `key` is the variable of the service the value is stored in; `choices`
 * makes it a select (D162).
 */
final class ExternalFieldData extends Data
{
    /**
     * @param  list<ExternalChoiceData>  $choices
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $secret,
        public bool $required,
        public ?string $placeholder = null,
        public ?string $hint = null,
        #[DataCollectionOf(ExternalChoiceData::class)]
        public array $choices = [],
    ) {}
}
