<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * InventorySource `patches[]` (protocol InventoryPatch, D140): the build
 * the image came from installed `to` where the repository's lockfile still
 * names `from`.
 */
final class InventoryPatch extends Data
{
    public function __construct(
        #[In(['npm', 'packagist'])]
        public string $ecosystem,
        #[Max(256), Regex(Grammar::PATCH_NAME)]
        public string $name,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $from,
        #[Max(96), Regex(Grammar::PATCH_VERSION)]
        public string $to,
    ) {}
}
