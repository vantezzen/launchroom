<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * How one logical database's data comes in (docs/25 §4.1), best first:
 * read on the same server through launchroomd's import relay when the old
 * platform runs there (D142, `db_import` source `same_host`), pulled by
 * the target server from a connection URL (D55), streamed from a dump file
 * the source already wrote to S3 (`db_import` source `remote_file`),
 * streamed from a dump at a link the user pasted (Heroku's
 * `pg:backups:url`, also `remote_file`), uploaded by the user, or not at all.
 */
enum DataPath: string
{
    case SameHost = 'same_host';
    case Url = 'url';
    case BackupFile = 'backup_file';
    case BackupLink = 'backup_link';
    case Upload = 'upload';
    case Empty = 'empty';
}
