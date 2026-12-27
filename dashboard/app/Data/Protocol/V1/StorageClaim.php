<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Enums\Storage\ClaimMode;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/** One server's claim on a volume of a storage, as another server read it (Report `storage.storages[].claims[]`, D170). */
final class StorageClaim extends Data
{
    public function __construct(
        #[Regex(Grammar::HOST_NAME)]
        public string $name,
        #[PublicIdOf('srv')]
        public string $server,
        public ClaimMode $mode,
        #[Min(1), Max(Limits::CLAIM_EPOCH)]
        public int $epoch,
    ) {}
}
