<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use Spatie\LaravelData\Data;

/**
 * One row of the run page (docs/25 §6): a project or environment, a
 * database's data, a volume's files or a domain, with its step list, its
 * transfer bar and the actions the viewer has.
 */
final class ImportRunItemData extends Data
{
    /**
     * @param  list<ImportItemStep>  $steps  the kind's steps in order
     */
    public function __construct(
        public string $id,
        public ImportItemKind $kind,
        /** The plan key. */
        public string $key,
        /** Service, environment or host name. */
        public string $label,
        /** "postgres-main → app2", "Staging environment", "/data". */
        public ?string $detail,
        public ImportItemStep $step,
        public array $steps,
        public ImportItemStatus $status,
        public ?ImportItemStep $failedStep,
        public ?string $message,
        public ?int $expectedBytes,
        public ?int $copiedBytes,
        public int $attempts,
        public ?string $startedAt,
        public ?string $finishedAt,
        /** Where it lives in launchroom once created (service, environment). */
        public ?string $href,
        /** The Needs-you question it waits for. */
        public ?string $question,
        /** Waiting for a rate limit or a server slot until then (ISO 8601). */
        public ?string $resumeAt,
        public bool $canRetry,
        public bool $canSkip,
        /** Skipping needs a confirmation that says this (a database's apps then run on empty data). */
        public ?string $skipWarning,
        /** Copy latest data (docs/25 §6.5): the copy ran and can run again with replace. */
        public bool $canCopyLatest,
        /** A database item waits for a dump the viewer can upload here (`imports.items.upload`). */
        public bool $canUpload = false,
    ) {}
}
