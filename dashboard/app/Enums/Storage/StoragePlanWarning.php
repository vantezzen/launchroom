<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What to know before data goes to a storage (D170, contract §10).
 */
enum StoragePlanWarning: string
{
    /** Its size is an estimate. */
    case Estimate = 'estimate';
    /** Fits only by the raw size, not by the estimate: needs a confirmation. */
    case EstimateTooBig = 'estimate_too_big';
    /** Fits only because the current data is emptied first: needs a confirmation. */
    case FitsAfterEmptying = 'fits_after_emptying';
    case Slow = 'slow';
    case NetworkDatabase = 'network_database';
    case UnknownSpeed = 'unknown_speed';
    /** Less than 10 % stays free. */
    case Tight = 'tight';
    case SizeUnknown = 'size_unknown';
    /** The network storage has no file locks, and this is a database. */
    case NoLock = 'no_lock';
    /** Apps on the server can reach the network storage themselves. */
    case FirewallOff = 'firewall_off';

    public function needsConfirmation(): bool
    {
        return in_array($this, [self::EstimateTooBig, self::FitsAfterEmptying], true);
    }
}
