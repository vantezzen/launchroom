<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * "Fixed automatically" (D140, docs/22 §9.2): what automatic security fixes did
 * in the last 30 days and what is on its way. Counts are of the fixes that
 * went live.
 */
final class AutomaticFixesData extends Data
{
    /**
     * @param  list<AutomaticFixData>  $fixes  on their way first, then newest first
     */
    public function __construct(
        /** Advisories fixed by updates that went live in the last 30 days. */
        public int $vulnerabilities,
        /** Services those updates went live in. */
        public int $services,
        public int $pending,
        public int $failed,
        public array $fixes,
    ) {}
}
