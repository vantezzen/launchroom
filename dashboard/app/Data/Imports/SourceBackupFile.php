<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A dump the source already wrote to S3 (Dokploy, Coolify): imported with
 * `db_import` source `remote_file` from a presigned URL made right before
 * the task (docs/25 §4.1). The format is read from the content, never the name.
 */
final class SourceBackupFile extends Data
{
    public function __construct(
        public string $objectKey,
        public SourceBackupStorage $storage,
        public ?int $sizeBytes = null,
        /** ISO 8601. */
        public ?string $takenAt = null,
        /** The logical database it holds; null: the server's only one. */
        public ?string $database = null,
    ) {}
}
