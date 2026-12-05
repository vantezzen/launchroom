<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * The S3 bucket a source writes its backups to. The keys are vault refs.
 */
final class SourceBackupStorage extends Data
{
    public function __construct(
        public string $endpoint,
        public string $bucket,
        public string $accessKey,
        public string $secretKey,
        public ?string $region = null,
        public bool $pathStyle = false,
    ) {}
}
