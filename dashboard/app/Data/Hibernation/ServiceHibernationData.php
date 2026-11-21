<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationMode;
use Spatie\LaravelData\Data;

/**
 * Settings → Hibernation of a service and the panel's Hibernation row
 * (docs/24 §13.1, §13.4): the mode, why a mode can't be chosen, the
 * recommendation and what its server last reported.
 */
final class ServiceHibernationData extends Data
{
    /**
     * @param  list<int>  $idleOptions  minutes
     */
    public function __construct(
        public HibernationMode $mode,
        public int $idleMinutes,
        public array $idleOptions,
        public HibernationEligibilityData $eligibility,
        public ?HibernationRecommendationData $recommendation,
        public ?HibernationStatusData $status,
        /** Hibernation was turned on but a blocking reason applies now: it stays awake. */
        public ?string $paused,
        public bool $canManage,
        /** Wake now / Hibernate now: the Start/Stop ability (deploy). */
        public bool $canOperate,
        public string $updateUrl,
        public string $dismissUrl,
        public string $wakeUrl,
        public string $hibernateUrl,
        /** Previews hibernate as a whole: their environment's setting. */
        public ?EnvironmentHibernationData $preview = null,
    ) {}
}
