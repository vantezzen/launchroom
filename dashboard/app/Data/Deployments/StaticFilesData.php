<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Data;

/**
 * A deployment served by the edge from its build's files (D149): how many
 * files and bytes the edges copied, once the first one reported them ready.
 */
final class StaticFilesData extends Data
{
    public function __construct(
        public ?int $files = null,
        public ?int $bytes = null,
    ) {}
}
