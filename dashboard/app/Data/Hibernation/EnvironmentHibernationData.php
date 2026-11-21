<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationMode;
use Spatie\LaravelData\Data;

/**
 * A preview's hibernation (docs/24 §2.2, §13.2): the project's setting, its
 * own opt-out, why it can't hibernate and what its server last reported.
 */
final class EnvironmentHibernationData extends Data
{
    public function __construct(
        public bool $projectEnabled,
        public int $idleMinutes,
        public HibernationMode $mode,
        public bool $off,
        public ?HibernationReasonData $reason,
        public ?HibernationStatusData $status,
        public bool $canManage,
        public bool $canOperate,
        public string $updateUrl,
        public string $wakeUrl,
        public string $hibernateUrl,
        public string $projectSettingsUrl,
    ) {}
}
