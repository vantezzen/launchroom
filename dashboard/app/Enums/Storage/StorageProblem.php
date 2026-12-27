<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * What is wrong with the address of a network storage
 * (Report.storage.storages[].problem, D170). Running services stay.
 */
enum StorageProblem: string
{
    /** The name gives no address right now; the last one is used and services may start. */
    case Unresolved = 'unresolved';
    /** The name leads to an address launchroom doesn't use. Nothing starts there. */
    case RefusedAddress = 'refused_address';
    /** The name leads to a public address nobody confirmed. Nothing starts there. */
    case PublicAddress = 'public_address';

    public function blocksStarts(): bool
    {
        return $this !== self::Unresolved;
    }
}
