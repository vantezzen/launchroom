<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceDatabaseEngine;
use Spatie\LaravelData\Data;

/**
 * A database server at the source (docs/25 §4). `databases` are the logical
 * databases on it (`app1`, `app2`); a server with several becomes one
 * launchroom database service holding all of them.
 */
final class SourceDatabase extends Data
{
    /**
     * @param  list<string>  $hostnames  how apps reach it (`postgres-main-x1`, its uuid, `postgres.railway.internal`), optionally `host:port`
     * @param  list<string>  $databases
     * @param  list<SourceDatabaseUser>  $users
     * @param  list<SourceUnsupported>  $unsupported
     */
    public function __construct(
        public string $ref,
        public string $name,
        public SourceDatabaseEngine $engine,
        public ?string $version = null,
        /** The image it runs, for flavour detection (`pgvector/pgvector:pg17`). */
        public ?string $image = null,
        /** An extension the image is built for (`pgvector`, `postgis`, `timescaledb`). */
        public ?string $flavour = null,
        public array $hostnames = [],
        public array $databases = [],
        public array $users = [],
        public DataAccess $access = new DataAccess,
        public ?int $sizeBytes = null,
        /** Redis-like engines: the data must survive (append-only file, used as a queue). */
        public bool $persistent = false,
        public array $unsupported = [],
    ) {}
}
