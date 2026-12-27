<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why launchroomd stopped, removed or restarted a container (report.json WorkloadEvent.reason, D68).
 */
enum WorkloadEventReason: string
{
    case Drained = 'drained';
    case NotDesired = 'not_desired';
    case SpecChanged = 'spec_changed';
    case Duplicate = 'duplicate';
    case PortNotBound = 'port_not_bound';
    /** A `restarted` event launchroomd caused: the health check kept failing for HealthSpec.restartAfter. */
    case Health = 'health';
    /** A `stopped` event: the service's hibernation group went to sleep (D115, docs/24). */
    case Hibernated = 'hibernated';
    /** A `stopped` event: a scheduled run was still going after ScheduleSpec.timeoutSeconds (D131). */
    case TimedOut = 'timed_out';
    /** A `stopped` event: launchroomd stopped a Meilisearch to load a dump into it; it starts again after the load (D161). */
    case DataLoad = 'data_load';
    /** A `stopped` event: another server took over the database's data on a shared storage, so launchroomd killed it here (D170). */
    case TakenOver = 'taken_over';
}
