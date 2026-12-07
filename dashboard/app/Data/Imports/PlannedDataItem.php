<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use Spatie\LaravelData\Data;

/**
 * The data of one logical database (docs/25 §4): copied into the planned
 * database service (`service` in project `project`), into its default
 * database (`targetDatabase` null) or into a named one (a source server
 * with several logical databases, D134). `dumpEngine` is the `db_import`
 * engine (the source's dump tool).
 */
final class PlannedDataItem extends Data
{
    public function __construct(
        public string $key,
        public string $project,
        public string $service,
        public string $source,
        public string $dumpEngine,
        public DataPath $path,
        public ?string $sourceDatabase = null,
        public ?string $targetDatabase = null,
        /** DataPath::Url and SameHost: vault ref of the connection URL, with the logical database in its path. DataPath::BackupLink: vault ref of the pasted link. */
        public ?string $urlRef = null,
        /** DataPath::BackupFile: the dump at the source's S3. */
        public ?SourceBackupFile $backup = null,
        public ?DataUnlock $unlock = null,
        public ?int $expectedBytes = null,
        /** The question it waits for, if any. */
        public ?string $question = null,
        /** The PlannedEnvironment key it fills; null: production. */
        public ?string $environment = null,
        /**
         * The `db_import` restore profile (`supabase`: roles, schema and data
         * into a Supabase template's database). Such a copy runs after the
         * project's first deploy, once the template migrated its schemas.
         */
        public ?string $profile = null,
        /** DataPath::SameHost: the container the server's import relay reads (D142). */
        public ?SameHostTarget $sameHost = null,
    ) {}

    /** The copy waits for the deployed project instead of preparing the database alone. */
    public function afterDeploy(): bool
    {
        return $this->profile !== null;
    }
}
