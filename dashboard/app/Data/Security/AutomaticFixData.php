<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * One automatic security fix on the Security page's "Fixed automatically" card
 * (D140, docs/22 §9.2): a package of one service updated at build time.
 */
final class AutomaticFixData extends Data
{
    public function __construct(
        /** `spt_` id. */
        public string $id,
        public string $package,
        public string $ecosystem,
        public string $fromVersion,
        public string $toVersion,
        /** `pending`, `deployed` or `failed`. */
        public string $status,
        public SecurityServiceRefData $service,
        /** When it went live or failed; when it started while pending. */
        public string $at,
        /** The deployment that carries it. */
        public ?string $deploymentHref,
        /** Repository-relative lockfile that still asks for the old version. */
        public ?string $lockfile,
        /** Plain words for a failed one. */
        public ?string $failure,
        /** Advisories of the old version it fixes (or will fix). */
        public int $vulnerabilities,
    ) {}
}
