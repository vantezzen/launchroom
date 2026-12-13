<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * BuildSummary `static` (D149, docs/04 §3.3): the build is a static site the
 * edge can serve without a container. `root` is the folder inside the image
 * with the files, `spa` answers unknown paths with /index.html, `base` is the
 * path the site was built for.
 */
final class StaticOutput extends Data
{
    public function __construct(
        #[Max(1024), Regex(Grammar::CONTAINER_PATH)]
        public string $root,
        public bool $spa = false,
        #[Max(128), Regex(Grammar::ROUTE_PATH_PREFIX)]
        public ?string $base = null,
    ) {}
}
