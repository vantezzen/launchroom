<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceBuilder;
use Spatie\LaravelData\Data;

/**
 * How the source builds an app (paths relative to the root directory).
 */
final class SourceBuild extends Data
{
    public function __construct(
        public SourceBuilder $builder = SourceBuilder::Auto,
        public ?string $dockerfile = null,
        public ?string $target = null,
        public ?string $installCommand = null,
        public ?string $buildCommand = null,
    ) {}
}
