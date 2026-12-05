<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use Spatie\LaravelData\Data;

/**
 * The top of every page of one import: which source, where it stands, and
 * what the viewer may do with it.
 */
final class ImportRunHeaderData extends Data
{
    public function __construct(
        public string $id,
        public ImportRunStatus $status,
        public ImportSourceKind $sourceKind,
        public string $sourceLabel,
        public ?string $account,
        /** Null once the source was removed. */
        public ?ImportSourceData $source,
        public bool $canUpdate,
        public bool $canCancel,
        public string $createdAt,
        public ?string $startedAt,
        public ?string $finishedAt,
        /** Why the run ended or stopped, one sentence. */
        public ?string $error,
    ) {}
}
