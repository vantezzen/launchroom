<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationFix;
use App\Enums\Hibernation\HibernationMode;
use Spatie\LaravelData\Data;

/**
 * Whether a service may hibernate and in which modes (docs/24 §3), computed
 * by App\Services\Hibernation\HibernationEligibility.
 */
final class HibernationEligibilityData extends Data
{
    /**
     * @param  list<HibernationModeOptionData>  $modes  the two "on" modes
     * @param  list<string>  $warnings
     * @param  list<HibernationCheckData>  $checks  domain, server and private network, with what each found
     */
    public function __construct(
        /** Lasting environments, App and Image services (docs/24 §3.1). */
        public bool $offered,
        /** The first domain, server or consumer reason: every mode is blocked. */
        public ?HibernationReasonData $general,
        /** The slowest of the last 5 starts, null when never measured. */
        public ?int $startMs,
        public ?SchedulerCheckData $scheduler,
        public array $modes,
        public array $warnings = [],
        public ?string $monitorHint = null,
        public array $checks = [],
    ) {}

    /**
     * Why $mode can't be used now, null when it can (the render leaves a
     * blocked service out of NodeState.hibernation, so it wakes).
     */
    public function blocker(HibernationMode $mode): ?HibernationReasonData
    {
        if (! $this->offered || $mode === HibernationMode::Off) {
            return null;
        }

        if ($this->general instanceof HibernationReasonData) {
            return $this->general;
        }

        foreach ($this->modes as $option) {
            if ($option->mode === $mode && ! $option->available) {
                return new HibernationReasonData(HibernationBlocker::SlowStart, (string) $option->reason, HibernationFix::HealthCheck);
            }
        }

        if ($this->scheduler instanceof SchedulerCheckData && ! $this->scheduler->acknowledged) {
            return new HibernationReasonData(HibernationBlocker::Scheduler, $this->scheduler->text, HibernationFix::Confirm);
        }

        return null;
    }

    public function allows(HibernationMode $mode): bool
    {
        return $this->offered && $mode->isOn() && ! $this->blocker($mode) instanceof HibernationReasonData;
    }
}
