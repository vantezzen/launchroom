<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * TaskCompletion.dataImport (protocol/schema/v1/task-completion.json): the
 * outcome of a db_import or volume_import task (D55, docs/14 §12.2).
 */
final class DataImportResult extends Data
{
    public const array FORMATS = ['postgres_custom', 'postgres_sql', 'mysql_sql', 'mongodb_archive', 'clickhouse_backup', 'redis_rdb', 'meilisearch_dump', 'tar', 'zip'];

    /**
     * @param  'inspect'|'import'  $mode
     * @param  list<string>|Optional  $warnings
     * @param  array{uid: int, gid: int}|null|Optional  $rootOwner
     */
    public function __construct(
        #[In(['inspect', 'import'])]
        public string $mode,
        public bool $empty,
        #[Min(0)]
        public int $durationMs,
        #[Min(0)]
        public int|Optional $tables = new Optional,
        #[Min(0)]
        public int|Optional $keys = new Optional,
        #[Min(0)]
        public int|Optional $sourceKeys = new Optional,
        #[Min(0)]
        public int|Optional $files = new Optional,
        #[Min(0)]
        public int|Optional $sizeBytes = new Optional,
        #[Max(64)]
        public string|Optional $serverVersion = new Optional,
        public array|null|Optional $rootOwner = new Optional,
        #[In(self::FORMATS)]
        public string|Optional $format = new Optional,
        public bool|Optional $compressed = new Optional,
        #[Max(64)]
        public string|Optional $sourceVersion = new Optional,
        #[Min(0)]
        public int|Optional $readBytes = new Optional,
        #[Min(0)]
        public int|Optional $sourceBytes = new Optional,
        public array|null|Optional $warnings = new Optional,
        /** Rows (Postgres, MySQL: from the statistics) or documents (MongoDB) the target holds (D145). */
        #[Min(0)]
        public int|Optional $rows = new Optional,
        /** The jobs a parallel copy dumped and restored with; absent for one stream (D145). */
        #[Min(0), Max(6)]
        public int|Optional $jobs = new Optional,
        /** How many databases a copy from a workload source copied (D148). */
        #[Min(0)]
        public int|Optional $databases = new Optional,
        /** A copy from a workload source found the same tables and exact row counts on both sides (D148); one through a stream read every file back from the disk and compared it (D170). */
        public bool|Optional $verified = new Optional,
        /** What happened to the files' extended attributes (volumes, docs/14 §9.12). */
        public FileDetails|null|Optional $fileDetails = new Optional,
        /** What passed through a stream and what it held (D170): both servers must name the same. */
        #[Min(0)]
        public int|Optional $chunks = new Optional,
        #[Regex(Grammar::HEX64)]
        public string|Optional $sha256 = new Optional,
        #[Min(0)]
        public int|Optional $contentBytes = new Optional,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'rootOwner.uid' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'rootOwner.gid' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'warnings' => ['sometimes', 'nullable', 'array', 'max:8'],
            'warnings.*' => ['string', 'max:256'],
        ];
    }
}
