<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What a storage_setup task does (D170).
 */
enum StorageSetupAction: string
{
    /** Set up a filesystem without a launchroom folder. */
    case Create = 'create';
    /** Take over a storage that has a marker. */
    case Adopt = 'adopt';
    /** Write a new filesystem on a blank whole disk first. */
    case Format = 'format';
    /** Make a disk another server had this server's: same storage, same volumes. */
    case TakeOver = 'take_over';
    /** Make a copy of a disk a storage of its own, with no volumes. */
    case Fork = 'fork';
}
