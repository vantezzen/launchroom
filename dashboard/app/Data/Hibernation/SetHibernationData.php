<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationMode;
use App\Support\Hibernation\WakeDuration;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

/**
 * Settings → Hibernation of a service (docs/24 §2.1, §3.2).
 */
final class SetHibernationData extends Data
{
    public function __construct(
        public HibernationMode $mode,
        #[In(WakeDuration::IDLE_OPTIONS)]
        public int $idleMinutes = 30,
        /** "Hibernate anyway, the scheduled jobs can wait": confirms the schedulers the build found. */
        public bool $acknowledgeSchedulers = false,
    ) {}
}
