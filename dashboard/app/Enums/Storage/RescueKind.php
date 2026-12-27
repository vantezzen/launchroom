<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/** What takes a dead server's services to another one without a copy (D170). */
enum RescueKind: string
{
    /** On storage another server sees too: start it there. */
    case Service = 'service';
    /** On a disk: attach it to another server, everything on it moves. */
    case Disk = 'disk';
}
