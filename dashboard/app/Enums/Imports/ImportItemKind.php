<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * One row of an import run (docs/25 §5): a launchroom project, the data of
 * one logical database, the files of one volume, one domain to switch, or
 * the files of one bucket.
 */
enum ImportItemKind: string
{
    case Project = 'project';
    case Database = 'database';
    case Volume = 'volume';
    case Domain = 'domain';
    /** The files of one bucket (D144). */
    case Bucket = 'bucket';

    /**
     * The item's steps in order (docs/25 §5.2).
     *
     * @return list<ImportItemStep>
     */
    public function steps(): array
    {
        return match ($this) {
            self::Project => [ImportItemStep::Create, ImportItemStep::Prepare, ImportItemStep::WaitForData, ImportItemStep::Deploy, ImportItemStep::Health, ImportItemStep::Ready],
            self::Database => [ImportItemStep::Reach, ImportItemStep::Copy, ImportItemStep::Verify, ImportItemStep::Done],
            self::Volume => [ImportItemStep::Upload, ImportItemStep::Fill, ImportItemStep::Filled],
            self::Domain => [ImportItemStep::Dns, ImportItemStep::Live],
            self::Bucket => [ImportItemStep::ListFiles, ImportItemStep::CopyFiles, ImportItemStep::FilesCopied],
        };
    }

    public function firstStep(): ImportItemStep
    {
        return $this->steps()[0];
    }
}
