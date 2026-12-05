<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\NeedsYouChoice;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Casts\Uncastable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

/**
 * `NeedsYouQuestion::$choices` from a stored plan: their values become the
 * enum cases again (laravel-data leaves a list of enums as strings), so a
 * question that offers fewer than its type's choices stays comparable.
 */
final class NeedsYouChoicesCast implements Cast
{
    /**
     * @param  CreationContext<Data>  $context
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        if (! is_array($value)) {
            return Uncastable::create();
        }

        return array_values(array_map(static fn (mixed $choice): NeedsYouChoice => $choice instanceof NeedsYouChoice ? $choice : NeedsYouChoice::from(is_string($choice) ? $choice : ''), $value));
    }
}
