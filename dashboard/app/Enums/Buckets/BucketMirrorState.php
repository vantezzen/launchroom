<?php

declare(strict_types=1);

namespace App\Enums\Buckets;

/**
 * What the primary's server is doing for a standby copy (Report.bucketMirrors[].state, D160).
 */
enum BucketMirrorState: string
{
    /** A pass runs. */
    case Syncing = 'syncing';
    /** Waiting for the next pass; the last one succeeded. */
    case Idle = 'idle';
    /** The last pass failed (`error` says why). */
    case Failing = 'failing';
}
