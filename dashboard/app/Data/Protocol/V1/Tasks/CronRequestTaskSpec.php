<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonTaskType;

/**
 * Run now of a request-path cron (protocol CronRequestTaskSpec, D139):
 * launchroomd requests the path of `workload`, a `cronRequests[]` entry of
 * its current desired state, once now. Nothing else travels: the method,
 * path, headers and target come from the signed state. Pinned to the
 * cron's server; its creator checks the `cronRequest` feature.
 */
final class CronRequestTaskSpec extends TaskSpec
{
    public function __construct(
        public string $workload,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::CronRequest;
    }
}
