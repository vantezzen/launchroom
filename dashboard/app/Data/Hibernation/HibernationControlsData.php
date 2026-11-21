<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationState;
use Spatie\LaravelData\Data;

/**
 * Wake now and Hibernate now in the service panel header (docs/24 §2.4):
 * present while the service (or its preview) is in a hibernation group.
 */
final class HibernationControlsData extends Data
{
    public function __construct(
        public HibernationState $state,
        /** Why Hibernate now can't run now (a hold), null when it can. */
        public ?string $hibernateBlocked,
        public string $wakeUrl,
        public string $hibernateUrl,
        /** The whole preview wakes and hibernates together. */
        public bool $preview,
    ) {}
}
