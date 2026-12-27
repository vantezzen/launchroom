<?php

declare(strict_types=1);

namespace App\Enums\Moves;

/** Where the panel of a move without a copy stands (D170, contract-2 §3.7). */
enum HandoverPhase: string
{
    /** Builds, images and backups, while everything still runs. */
    case Preparing = 'preparing';
    case Stopping = 'stopping';
    /** The source lets go of the data. */
    case Releasing = 'releasing';
    /** A person moves the disk at the provider. */
    case Attaching = 'attaching';
    /** The target marks the disk as its own and compares it. */
    case Checking = 'checking';
    case Starting = 'starting';
    /** Cancelled: the disk goes back. */
    case Returning = 'returning';
    case Ended = 'ended';
}
