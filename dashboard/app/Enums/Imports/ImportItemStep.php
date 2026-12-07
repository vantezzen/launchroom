<?php

declare(strict_types=1);

namespace App\Enums\Imports;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Where an import item is in its kind's sequence (docs/25 §5.2). Each step
 * leads only to the next one of the same kind; the last one is final.
 *
 * - project: create (ApplyBlueprint without deploying) → prepare (its
 *   databases start alone, prepare_import) → wait_for_data → deploy →
 *   health → ready;
 * - database: reach (db_import inspect) → copy (db_import replace) →
 *   verify (row or document counts) → done;
 * - volume: upload (waits for the user's archive) → fill (volume_import) → filled;
 * - domain: dns (added, waits for the records to point here) → live;
 * - bucket: list_files (object_copy inspect) → copy_files (object_copy copy) → files_copied.
 */
enum ImportItemStep: string implements HasTransitionTable
{
    use HasTransitions;

    case Create = 'create';
    case Prepare = 'prepare';
    case WaitForData = 'wait_for_data';
    case Deploy = 'deploy';
    case Health = 'health';
    case Ready = 'ready';
    case Reach = 'reach';
    case Copy = 'copy';
    case Verify = 'verify';
    case Done = 'done';
    case Upload = 'upload';
    case Fill = 'fill';
    case Filled = 'filled';
    case Dns = 'dns';
    case Live = 'live';
    case ListFiles = 'list_files';
    case CopyFiles = 'copy_files';
    case FilesCopied = 'files_copied';

    public function allowedTransitions(): array
    {
        $steps = $this->kind()->steps();
        $index = array_search($this, $steps, true);
        $next = $steps[(int) $index + 1] ?? null;

        return $next === null ? [] : [$next];
    }

    public function kind(): ImportItemKind
    {
        return match ($this) {
            self::Create, self::Prepare, self::WaitForData, self::Deploy, self::Health, self::Ready => ImportItemKind::Project,
            self::Reach, self::Copy, self::Verify, self::Done => ImportItemKind::Database,
            self::Upload, self::Fill, self::Filled => ImportItemKind::Volume,
            self::Dns, self::Live => ImportItemKind::Domain,
            self::ListFiles, self::CopyFiles, self::FilesCopied => ImportItemKind::Bucket,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Create => 'Create',
            self::Prepare => 'Prepare databases',
            self::WaitForData => 'Wait for data',
            self::Deploy => 'Deploy',
            self::Health => 'Health check',
            self::Ready => 'Ready',
            self::Reach => 'Reach the database',
            self::Copy => 'Copy data',
            self::Verify => 'Check tables',
            self::Done => 'Copied',
            self::Upload => 'Wait for files',
            self::Fill => 'Copy files',
            self::Filled => 'Copied',
            self::Dns => 'Point DNS here',
            self::Live => 'Serves traffic',
            self::ListFiles => 'List files',
            self::CopyFiles => 'Copy files',
            self::FilesCopied => 'Copied',
        };
    }
}
