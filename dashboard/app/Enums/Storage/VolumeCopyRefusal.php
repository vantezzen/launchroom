<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why a copy to another storage didn't run or was stopped (D170). The source is unchanged in every case.
 */
enum VolumeCopyRefusal: string
{
    case NoSpace = 'no_space';
    case SpaceRanOut = 'space_ran_out';
    case StorageMissing = 'storage_missing';
    /** The server's state has the volume somewhere else. */
    case SourceNotDeclared = 'source_not_declared';
    /** The server's state already uses the target. */
    case TargetDeclared = 'target_declared';
    case SourceInUse = 'source_in_use';
    case SourceChanged = 'source_changed';
    case UnsupportedFiles = 'unsupported_files';
    /** What was read back from the target wasn't what was written, twice. */
    case TargetDiffers = 'target_differs';
}
