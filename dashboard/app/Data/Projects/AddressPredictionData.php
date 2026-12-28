<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Data;

/**
 * The free addresses a project would get if it were created now.
 */
final class AddressPredictionData extends Data
{
    /**
     * @param  list<string|null>  $hostnames  one per asked service, in order; null while launchroom can only choose it on creation
     */
    public function __construct(
        public array $hostnames,
    ) {}
}
