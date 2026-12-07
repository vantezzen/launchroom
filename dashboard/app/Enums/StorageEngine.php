<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The S3 server a Bucket service runs (D144), with a driver in
 * App\Drivers\StorageEngines. versitygw keeps objects as plain files on
 * the service's volume, so volume backups, exports and SFTP work unchanged.
 */
enum StorageEngine: string
{
    case Versitygw = 'versitygw';

    public function label(): string
    {
        return match ($this) {
            self::Versitygw => 'versitygw',
        };
    }
}
