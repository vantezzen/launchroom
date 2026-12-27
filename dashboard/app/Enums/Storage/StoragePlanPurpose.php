<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What a storage plan is for (D170). Whether an unknown size may pass
 * depends on it: never where something is stopped or emptied first.
 */
enum StoragePlanPurpose: string
{
    case NewService = 'new_service';
    case Move = 'move';
    case RestoreInPlace = 'restore_in_place';
    case RestoreAsNew = 'restore_as_new';
    case Verification = 'verification';
    case ReplaceServer = 'replace_server';
    case ServerMove = 'server_move';
    case EnvironmentCopy = 'environment_copy';
    case DatabaseUpgrade = 'database_upgrade';
    case Import = 'import';

    public function allowsUnknownSize(): bool
    {
        return in_array($this, [self::NewService, self::RestoreAsNew, self::Verification, self::ReplaceServer], true);
    }
}
