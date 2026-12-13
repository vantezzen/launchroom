<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Which bucket at the provider holds one bucket of the service (D150).
 */
final class RemoteBucketInput extends Data
{
    public function __construct(
        #[Regex(Grammar::BUCKET)]
        public string $name,
        #[Regex(Grammar::BUCKET)]
        public string $remote,
    ) {}
}
