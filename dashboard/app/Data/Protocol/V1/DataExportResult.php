<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * TaskCompletion.dataExport (protocol/schema/v1/task-completion.json): the
 * file a db_export or volume_export task uploaded (D55, docs/14 §12.2).
 */
final class DataExportResult extends Data
{
    public function __construct(
        #[In(DataImportResult::FORMATS)]
        public string $format,
        #[Min(0)]
        public int $sizeBytes,
        #[Min(0)]
        public int $chunks,
        #[Regex(Grammar::HEX64)]
        public string $sha256,
        #[Min(0)]
        public int $durationMs,
        public bool|Optional $compressed = new Optional,
        /** What happened to the files' extended attributes (volumes, docs/14 §9.12). */
        public FileDetails|null|Optional $fileDetails = new Optional,
        /** What a stream held (D170). */
        #[Min(0)]
        public int|Optional $files = new Optional,
        #[Min(0)]
        public int|Optional $contentBytes = new Optional,
    ) {}
}
