<?php

declare(strict_types=1);

namespace App\Enums\Moves;

/** Whether the image of a moving service runs on a server with another processor (docs/14 §13.3). */
enum MoveImagePlatform: string
{
    case Fits = 'fits';
    /** The registry names its platforms, and the target's isn't among them. */
    case Missing = 'missing';
    /** The registry answered and names none: someone has to accept it. */
    case Unknown = 'unknown';
    case Unreachable = 'unreachable';
}
