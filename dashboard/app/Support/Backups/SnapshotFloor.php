<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Backups\BackupSubject;
use App\Enums\DatabaseEngine;

/**
 * The smallest dump a working database can produce (U48, D124, docs/14
 * §7). Every engine's dump format carries a header even for an empty
 * database (pg_dump's custom format and mysqldump's comment block are
 * hundreds of bytes, an RDB file at least its magic, version, end marker
 * and checksum), so a snapshot below the floor is a dump that didn't
 * happen: the run fails with "The backup was empty" instead of counting
 * as a backup. Volumes have no floor: an empty folder is a valid backup.
 */
final class SnapshotFloor
{
    /** Bytes; null: no floor for this subject. */
    public static function bytes(BackupSubject $subject, ?DatabaseEngine $engine): ?int
    {
        if ($subject === BackupSubject::BaseBackup) {
            return 1;
        }

        if ($subject !== BackupSubject::Database) {
            return null;
        }

        return match ($engine) {
            DatabaseEngine::Postgres, DatabaseEngine::MySql, DatabaseEngine::MariaDb => 64,
            // "REDIS0011" + EOF + 8-byte checksum.
            DatabaseEngine::Redis, DatabaseEngine::Valkey => 18,
            DatabaseEngine::MongoDb => 16,
            default => 1,
        };
    }

    /** Whether a reported snapshot size is too small to hold a dump. */
    public static function isEmpty(BackupSubject $subject, ?DatabaseEngine $engine, ?int $sizeBytes): bool
    {
        $floor = self::bytes($subject, $engine);

        return $floor !== null && ($sizeBytes ?? 0) < $floor;
    }

    public static function message(?int $sizeBytes): string
    {
        return 'The backup was empty: the dump had '.($sizeBytes ?? 0).' bytes, less than an empty database. Check that the database is running and that its user can read it, then back up again.';
    }
}
