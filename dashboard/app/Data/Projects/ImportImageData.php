<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * "Deploy an image" (`POST /projects/image`, U04): a new project with one
 * image service, deployed right away unless `deploy` is false. Without a
 * port the service runs in the background (no address).
 */
final class ImportImageData extends Data
{
    public function __construct(
        #[Min(1), Max(100)]
        public string $name,
        #[Min(1), Max(512)]
        public string $image,
        #[Min(1), Max(63)]
        public string $serviceName,
        #[Between(1, 65535)]
        public ?int $port = null,
        public bool $deploy = true,
    ) {}
}
