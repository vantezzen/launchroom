<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Attributes\SharedFacts;
use App\Support\Canvas\NodeStatus;

/**
 * Why a node (or an environment summary) shows its status line. Set by
 * {@see NodeStatus}; code compares reasons, never labels.
 */
#[SharedFacts('isNotServing')]
enum NodeStatusReason: string
{
    case RemovalStaged = 'removal_staged';
    case Disabled = 'disabled';
    case Stopped = 'stopped';
    /** An import or restore holds it; `NodeStatusData::$detail` says which. */
    case Paused = 'paused';
    /** A move of its data to another storage stopped it for a moment (D170). */
    case Moving = 'moving';
    /** Its data is on a storage its server can't use now (D170). */
    case WaitingForStorage = 'waiting_for_storage';
    case Deploying = 'deploying';
    case Queued = 'queued';
    /** The latest deploy failed and nothing serves. */
    case DeployFailed = 'deploy_failed';
    /** The latest deploy failed and the previous version still serves. */
    case LastDeployFailed = 'last_deploy_failed';
    case NotDeployed = 'not_deployed';
    /** Its server is offline, or a stateful service's server is down. */
    case ServerDown = 'server_down';
    /** Its server stopped reporting; its containers probably still run. */
    case ServerUnreachable = 'server_unreachable';
    case Degraded = 'degraded';
    case Crashed = 'crashed';
    case Unhealthy = 'unhealthy';
    case NotRunning = 'not_running';
    case Starting = 'starting';
    /** Hibernation stopped it while nobody used it; it wakes on the next request (D115, docs/24 §10). */
    case Hibernating = 'hibernating';
    /** Starting after hibernation. */
    case Waking = 'waking';
    /** Its last wake was refused: its server is short on memory (docs/24 §8.1). */
    case WakeRefused = 'wake_refused';
    case Live = 'live';
    case Running = 'running';
    /** A Bucket service whose files live at a provider here: nothing runs, apps reach the provider (D150). */
    case AtProvider = 'at_provider';
    /** An external service with values here; its check passed or there is nothing to check (D159). */
    case External = 'external';
    /** An external service without values in this environment (D159). */
    case ExternalMissing = 'external_missing';
    /** An external service whose last check failed (D159); `cause` says what the provider answered. */
    case ExternalCheckFailed = 'external_check_failed';
    /** An external service previews are left out of (D159): connections inject nothing here. */
    case ExternalLeftOut = 'external_left_out';
    /** Environment summaries (NodeStatus::aggregate). */
    case NoServices = 'no_services';
    case ServicesFailed = 'services_failed';
    case ServicesNeedAttention = 'services_need_attention';
    case PartlyRunning = 'partly_running';

    public function label(): string
    {
        return match ($this) {
            self::RemovalStaged => 'Removal staged',
            self::Disabled => 'Disabled',
            self::Stopped => 'Stopped',
            self::Paused => 'Paused',
            self::Moving => 'Moving its data',
            self::WaitingForStorage => 'Waiting for its storage',
            self::Deploying => 'Deploying',
            self::Queued => 'Queued',
            self::DeployFailed => 'Failed',
            self::LastDeployFailed => 'Last deploy failed',
            self::NotDeployed => 'Not deployed',
            self::ServerDown => 'Server offline',
            self::ServerUnreachable => 'Server offline',
            self::Degraded => 'Degraded',
            self::Crashed => 'Crashed',
            self::Unhealthy => 'Unhealthy',
            self::NotRunning => 'Not running',
            self::Starting => 'Starting',
            self::Hibernating => 'Hibernating',
            self::Waking => 'Waking up',
            self::WakeRefused => 'Can’t wake',
            self::Live => 'Live',
            self::Running => 'Running',
            self::AtProvider => 'At the provider',
            self::External => 'Configured',
            self::ExternalMissing => 'Missing values',
            self::ExternalCheckFailed => 'Check failed',
            self::ExternalLeftOut => 'Not in previews',
            self::NoServices => 'No services',
            self::ServicesFailed => 'Services failed',
            self::ServicesNeedAttention => 'Services need attention',
            self::PartlyRunning => 'Partly running',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::RemovalStaged, self::Disabled, self::Stopped, self::Queued, self::NotDeployed, self::NoServices, self::Hibernating, self::ExternalLeftOut => StatusTone::Idle,
            self::ExternalMissing, self::ExternalCheckFailed, self::WakeRefused, self::Paused, self::LastDeployFailed, self::Degraded, self::ServerUnreachable, self::Unhealthy, self::NotRunning, self::WaitingForStorage, self::ServicesNeedAttention => StatusTone::Warning,
            self::Deploying, self::Moving, self::Starting, self::Waking => StatusTone::Progress,
            self::DeployFailed, self::ServerDown, self::Crashed, self::ServicesFailed => StatusTone::Failed,
            self::Live, self::Running, self::PartlyRunning, self::AtProvider, self::External => StatusTone::Active,
        };
    }

    /**
     * The live deployment should serve but its containers don't (D108):
     * then it never says "Live". Stopped is not one of them: a stopped
     * service's live deployment says "Stopped" by itself, and a hibernating
     * one wakes on the next request (docs/24 §10).
     */
    public function isNotServing(): bool
    {
        return in_array($this, [self::NotRunning, self::Crashed, self::Unhealthy, self::ServerDown, self::ServerUnreachable, self::Paused, self::Moving, self::WaitingForStorage, self::WakeRefused], true);
    }

    public function isFailedDeploy(): bool
    {
        return $this === self::DeployFailed || $this === self::LastDeployFailed;
    }
}
