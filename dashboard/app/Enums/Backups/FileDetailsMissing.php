<?php

declare(strict_types=1);

namespace App\Enums\Backups;

/** Why a volume's files came without their extended attributes (docs/14 §9.12). */
enum FileDetailsMissing: string
{
    /** The helper that reads and writes them couldn't run. */
    case Unavailable = 'unavailable';
    /** The backup is older than the feature, or was taken without them. */
    case NotInBackup = 'not_in_backup';
    /** A copy of another platform's volume takes the files without them. */
    case NotCopied = 'not_copied';
}
