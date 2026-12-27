<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * How the interface draws a place for data (D170).
 */
enum StorageType: string
{
    /** The disk Docker keeps volumes on. */
    case Own = 'own';
    case Disk = 'disk';
    case Network = 'network';
}
