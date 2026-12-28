<?php

declare(strict_types=1);

namespace App\Enums\Alerts;

/**
 * The built-in alert rules (docs/15 §3.4). Rules are on by default except
 * the opt-in ones ({@see self::enabledByDefault()}); teams switch rules on
 * or off and tune thresholds in Settings → Notifications
 * (`alert_rule_settings`). Values are stored: never rename a case value.
 */
enum AlertRule: string
{
    case DeployFailed = 'deploy_failed';
    case ServiceUnhealthy = 'service_unhealthy';
    case ErrorRateHigh = 'error_rate_high';
    case ServerOffline = 'server_offline';
    case CpuHigh = 'cpu_high';
    case MemoryHigh = 'memory_high';
    case DiskFull = 'disk_full';
    /** At its recent growth the disk is full within a week (D169). */
    case DiskFilling = 'disk_filling';
    /** A disk or network share with services on it is gone (D170). */
    case StorageMissing = 'storage_missing';
    /** Two servers use a disk that only one may use (D170). */
    case StorageConflict = 'storage_conflict';
    /** Moving a service's data would stop it for longer than agreed, so the move asks (D170). */
    case StorageMoveWaiting = 'storage_move_waiting';
    case CertificateExpiring = 'certificate_expiring';
    case BackupFailed = 'backup_failed';
    /** A managed Postgres, MySQL or MariaDB runs out of connections (D180). */
    case ConnectionsHigh = 'connections_high';
    /** A finding of a service instance became "Action needed" (docs/22 §10). */
    case Vulnerability = 'vulnerability';
    /** An edge serves its routes without the web firewall it was asked to run (docs/22 §6.6). */
    case WafUnavailable = 'waf_unavailable';
    /** An edge's web server isn't serving (port taken, config refused). */
    case IngressDown = 'ingress_down';
    /** A domain still has no certificate, or its CA's rate limit was hit. */
    case CertificateFailed = 'certificate_failed';
    /** A live replica exited with an error (opt-in). */
    case ServiceCrashed = 'service_crashed';
    /** A cron run failed or was missed (opt-in). */
    case CronFailed = 'cron_failed';
    /** launchroom's own services restarted, ran out of memory or stayed unhealthy. */
    case ControlPlaneDegraded = 'control_plane_degraded';
    /** Background jobs wait longer than they should. */
    case QueueBacklog = 'queue_backlog';
    /** Newer releases of image services (D106): one digest per team. */
    case UpdateAvailable = 'update_available';
    /** A Bucket service's copy on another server falls behind, or its guard holds deletions back (D160). */
    case BucketCopy = 'bucket_copy';

    /** Minutes a resolved alert can reopen without a new notification (flap guard). */
    public const int COOLDOWN_MINUTES = 10;

    public function label(): string
    {
        return match ($this) {
            self::DeployFailed => 'A deploy fails or is rolled back',
            self::ServiceUnhealthy => 'A service keeps crashing or fails its health check',
            self::ErrorRateHigh => 'Requests start failing',
            self::ServerOffline => 'A server goes offline',
            self::CpuHigh => 'CPU stays high',
            self::MemoryHigh => 'Memory stays high',
            self::DiskFull => 'A disk is nearly full',
            self::DiskFilling => 'A disk will be full soon',
            self::StorageMissing => 'Storage goes missing',
            self::StorageConflict => 'Two servers use the same disk',
            self::StorageMoveWaiting => 'A move to another storage needs approval',
            self::CertificateExpiring => 'A certificate is about to expire',
            self::BackupFailed => 'A backup fails',
            self::ConnectionsHigh => 'A database is running out of connections',
            self::Vulnerability => 'A service needs a security update',
            self::WafUnavailable => 'The web firewall stops working on a server',
            self::IngressDown => 'A server stops serving your domains',
            self::CertificateFailed => 'A certificate can’t be issued',
            self::ServiceCrashed => 'A running service crashes',
            self::CronFailed => 'A cron job fails or doesn’t run',
            self::ControlPlaneDegraded => 'launchroom’s own services fail',
            self::QueueBacklog => 'Background work falls behind',
            self::UpdateAvailable => 'A newer version of an app is available',
            self::BucketCopy => 'A bucket’s copy falls behind',
        };
    }

    /**
     * One line under the label. Thresholds are rendered by the UI as an
     * inline sentence, so these explain only what the label can't.
     */
    public function description(): string
    {
        return match ($this) {
            self::DeployFailed => 'Production and other lasting environments, also when launchroom puts the previous version back after a new one failed. Previews don’t send alerts.',
            self::ServiceUnhealthy => 'A replica is down, unhealthy or restarting again and again for 3 minutes.',
            self::ErrorRateHigh => 'Server errors (5xx) out of all requests, once there are at least 50.',
            self::ServerOffline => 'No contact for 5 minutes. You get another message when it is back.',
            self::CpuHigh => 'Average over the whole server, without CPU other customers of the host take.',
            self::MemoryHigh => 'Memory in use out of what the server has.',
            self::DiskFull => 'A server’s built-in disk, and every disk or network storage you added.',
            self::DiskFilling => 'Less than a week left at the growth of the last two days.',
            self::StorageMissing => 'A disk or network storage is gone, read-only or was swapped for 2 minutes. Its services stop until it is back.',
            self::StorageConflict => 'A disk made for one server is connected to two. Writing from both destroys the data on it.',
            self::StorageMoveWaiting => 'The service would be down for longer than expected. It keeps running until you decide.',
            self::CertificateExpiring => 'Renewal starts 30 days before expiry, so this alert means renewal keeps failing.',
            self::BackupFailed => 'Database, volume and launchroom backups.',
            self::ConnectionsHigh => 'Connections in use out of what PostgreSQL, MySQL or MariaDB allows. At the limit, apps get errors instead of a connection.',
            self::Vulnerability => 'Only for findings marked Action needed on the Security page, and once when an automatic security update doesn’t go live.',
            self::WafUnavailable => 'The server keeps serving requests without the firewall for 5 minutes.',
            self::IngressDown => 'Its web server is down for 2 minutes, for example because another program holds port 80.',
            self::CertificateFailed => '30 minutes after the domain’s DNS is correct, or right away when the certificate authority’s limit is reached.',
            self::ServiceCrashed => 'A replica exits with an error while it serves. At most one message an hour per service.',
            self::CronFailed => 'A run exits with an error, or a scheduled run didn’t start.',
            self::ControlPlaneDegraded => 'The dashboard stopped answering, or one of launchroom’s services was restarted or stayed down for 5 minutes. Goes to the team of the dashboard’s server.',
            self::QueueBacklog => 'The oldest waiting background job is older than 5 minutes. Goes to the team of the dashboard’s server.',
            self::UpdateAvailable => 'Image services and apps from templates. One message lists them all, at most once a week.',
            self::BucketCopy => 'The copy on another server hasn’t caught up for 30 minutes, or many files were deleted and the copy keeps them until you confirm.',
        };
    }

    /** Settings grouping: what the rule is about. */
    public function group(): string
    {
        return match ($this) {
            self::DeployFailed, self::ServiceUnhealthy, self::ErrorRateHigh, self::ServiceCrashed, self::CronFailed, self::UpdateAvailable => 'services',
            self::ServerOffline, self::CpuHigh, self::MemoryHigh, self::DiskFull, self::DiskFilling, self::StorageMissing, self::StorageConflict, self::StorageMoveWaiting, self::IngressDown,
            self::ControlPlaneDegraded, self::QueueBacklog => 'servers',
            self::CertificateExpiring, self::BackupFailed, self::CertificateFailed, self::BucketCopy, self::ConnectionsHigh => 'data',
            self::Vulnerability, self::WafUnavailable => 'security',
        };
    }

    /**
     * Opt-in rules: a crash or a failed cron run can be routine for some
     * apps, so teams turn these on themselves.
     */
    public function enabledByDefault(): bool
    {
        return ! in_array($this, [self::ServiceCrashed, self::CronFailed], true);
    }

    /**
     * Rules about launchroom itself: they only fire for the team of the
     * dashboard's server, so Settings marks them "For the instance owner".
     */
    public function forInstanceOwner(): bool
    {
        return in_array($this, [self::ControlPlaneDegraded, self::QueueBacklog], true);
    }

    public function defaultSeverity(): AlertSeverity
    {
        return match ($this) {
            self::DeployFailed, self::ServiceUnhealthy, self::ServerOffline, self::BackupFailed, self::IngressDown, self::StorageMissing, self::StorageConflict => AlertSeverity::Critical,
            default => AlertSeverity::Warning,
        };
    }

    /**
     * The tunable threshold: bounds, step and unit ('%' or 'days'); null for
     * rules without one.
     *
     * @return array{min: float, max: float, step: float, unit: string, default: float}|null
     */
    public function threshold(): ?array
    {
        return match ($this) {
            self::ErrorRateHigh => ['min' => 1.0, 'max' => 100.0, 'step' => 1.0, 'unit' => '%', 'default' => 5.0],
            self::CpuHigh, self::MemoryHigh => ['min' => 10.0, 'max' => 100.0, 'step' => 1.0, 'unit' => '%', 'default' => 90.0],
            self::DiskFull => ['min' => 50.0, 'max' => 99.0, 'step' => 1.0, 'unit' => '%', 'default' => 90.0],
            self::ConnectionsHigh => ['min' => 50.0, 'max' => 99.0, 'step' => 1.0, 'unit' => '%', 'default' => 80.0],
            self::CertificateExpiring => ['min' => 1.0, 'max' => 29.0, 'step' => 1.0, 'unit' => 'days', 'default' => 14.0],
            default => null,
        };
    }

    /**
     * How long (minutes) the condition must last; null for rules without one.
     *
     * @return array{min: int, max: int, default: int}|null
     */
    public function duration(): ?array
    {
        return match ($this) {
            self::ErrorRateHigh => ['min' => 1, 'max' => 30, 'default' => 5],
            self::ConnectionsHigh => ['min' => 1, 'max' => 30, 'default' => 3],
            self::CpuHigh, self::MemoryHigh => ['min' => 1, 'max' => 30, 'default' => 10],
            default => null,
        };
    }

    /**
     * Minutes after a notification before a new occurrence of a firing
     * alert notifies again; null: condition rules never repeat.
     */
    public function repeatAfterMinutes(): ?int
    {
        return match ($this) {
            self::DeployFailed => 10,
            self::BackupFailed => 360,
            // A second advisory for the same service notifies again (docs/22 §10).
            self::Vulnerability => 60,
            // A digest: news about more apps notifies again after a week.
            self::UpdateAvailable => 7 * 24 * 60,
            default => null,
        };
    }
}
