<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\StaticSites\StaticSiteFailure;
use App\Enums\StaticSites\StaticSiteState;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Report `staticSites[]` (D149): an edge's view of one site of its NodeState's
 * staticSites. `files` and `bytes` once ready; `failure` and `message` when
 * the copy failed (retried while the site stays listed).
 */
final class StaticSiteStatus extends Data
{
    public const string ID_PATTERN = '/^[0-9a-f]{64}$/D';

    public function __construct(
        #[Regex(self::ID_PATTERN)]
        public string $id,
        public StaticSiteState $state,
        #[Min(0), Max(100000)]
        public ?int $files = null,
        #[Min(0)]
        public ?int $bytes = null,
        public ?StaticSiteFailure $failure = null,
        #[Max(1024)]
        public ?string $message = null,
    ) {}
}
