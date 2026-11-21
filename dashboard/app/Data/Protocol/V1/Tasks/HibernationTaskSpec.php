<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Hibernation\HibernationAction;

/**
 * Wakes a hibernation group or hibernates it now (protocol HibernationTaskSpec,
 * "Wake now", "Hibernate now", docs/24 §2.4). Pinned to the server that runs
 * the group; succeeds once launchroomd accepted the action.
 */
final class HibernationTaskSpec extends TaskSpec
{
    public function __construct(
        public string $group,
        public HibernationAction $action,
        /** Wake even when the memory check would refuse ("Wake anyway"); wake only. */
        public ?bool $force = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::Hibernation;
    }

    public function requiredFeatures(): array
    {
        return [DaemonFeature::Hibernation];
    }
}
