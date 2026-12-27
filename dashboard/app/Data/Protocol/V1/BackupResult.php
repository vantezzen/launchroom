<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * TaskCompletion.backup (protocol/schema/v1/task-completion.json).
 */
final class BackupResult extends Data
{
    public function __construct(
        #[Regex(Grammar::SNAPSHOT_ID)]
        public string $snapshotId,
        #[Min(0)]
        public int $sizeBytes,
        #[Min(0)]
        public int $durationMs,
        #[Min(0)]
        public int|Optional $addedBytes = new Optional,
        /** The data's size on the server's disk, what a restore needs room for (D170). */
        #[Min(0)]
        public int|null|Optional $liveBytes = new Optional,
        /** What happened to the files' extended attributes (volumes, docs/14 §9.12). */
        public FileDetails|null|Optional $fileDetails = new Optional,
    ) {}
}
