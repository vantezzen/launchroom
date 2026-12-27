<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/** What launchroom suggests for a service on a disk that is filling up (D170), in the order it is tried. */
enum StorageSuggestionKind: string
{
    /** Much of the database is unused space that a move would copy along. */
    case CleanUp = 'clean_up';
    /** Another storage of the server has room and is fast enough. */
    case Move = 'move';
    /** There is room for a database, but not where one should be. */
    case Unsuitable = 'unsuitable';
    /** Nothing has room. */
    case AddStorage = 'add_storage';
}
