<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use SensitiveParameter;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * New keys for the provider (checked before they are stored) and whether
 * previews use the provider too (D150). Null leaves a setting as it is.
 */
final class UpdateExternalStorageInput extends Data
{
    public function __construct(
        #[Max(256), SensitiveParameter]
        public ?string $accessKeyId = null,
        #[Max(512), SensitiveParameter]
        public ?string $secretAccessKey = null,
        public ?bool $previewsInherit = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['previewsInherit' => $this->previewsInherit, 'credentials' => '[redacted]'];
    }
}
