<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Enums\DatabaseEngine;
use App\Enums\TaskBackedAccessStatus;
use Spatie\LaravelData\Data;

/**
 * A database opened for `launchroom run` (docs/16 §3.3, docs/09 R39), only for
 * the token that opened it.
 */
final class DatabaseAccessResource extends Data
{
    /**
     * @param  list<string>  $addresses  where the port may answer, best first
     * @param  list<string>  $allowFrom
     */
    public function __construct(
        public string $id,
        public TaskBackedAccessStatus $status,
        public ?DatabaseEngine $engine,
        public array $addresses,
        /** Null until the server listens. */
        public ?int $port,
        public ?string $database,
        public string $username,
        /** Null once it ended. */
        public ?string $password,
        /** The certificate to trust; it names the first address. */
        public ?string $certificatePem,
        public bool $allowWrites,
        public array $allowFrom,
        /** New connections a minute the server takes from one address; fewer on an older server. */
        public int $connectionsPerMinute,
        /** Connections it takes at a time: a share of what the database allows, known once the server listens. */
        public int $connectionLimit,
        public string $expiresAt,
        /** Why it ended. */
        public ?string $endReason,
    ) {}
}
