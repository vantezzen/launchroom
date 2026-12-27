<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What can be done with a disk or network share found on a server (D170).
 */
enum FoundDiskAction: string
{
    /** Set it up with the filesystem it has. */
    case Create = 'create';
    /** It is a storage of this installation from before: use it with its data. */
    case Adopt = 'adopt';
    /** Blank, as far as the server sees: format it first. */
    case Format = 'format';
    /** Another server's shared storage: use it here too. */
    case Join = 'join';
    /** Another server's disk that was attached here: it changes its server with everything on it. */
    case TakeOver = 'take_over';
    /** On its way to a third server: use it here instead. */
    case Redirect = 'redirect';
    /** A copy of a disk another server still uses, such as a provider's snapshot. */
    case Fork = 'fork';
}
