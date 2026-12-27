<?php

declare(strict_types=1);

namespace App\Enums\Alerts;

/**
 * What a delivery tells a channel (docs/15 §3.3, webhook `type`). Besides
 * alerts, a channel can subscribe to news about deployments and imports
 * ({@see self::subscribable()}, `alert_channels.events`, D124, D134): those
 * deliveries name a deployment or an import run, not an alert.
 */
enum AlertDeliveryEvent: string
{
    case Fired = 'fired';
    case Repeated = 'repeated';
    case Resolved = 'resolved';
    case Test = 'test';
    /** A deployment of a lasting environment went live. */
    case Live = 'live';
    /** launchroom rolled a new version back after it went live (probation). */
    case RolledBack = 'rolled_back';
    /** A pull request's preview went live. */
    case PreviewReady = 'preview_ready';
    /** An import from another platform finished (D134). */
    case ImportFinished = 'import_finished';
    /** An import waits for an answer or a retry (D134). */
    case ImportNeedsYou = 'import_needs_you';

    /** The webhook event type (`alert.fired`, `deployment.live`, …). */
    public function type(): string
    {
        return match ($this) {
            self::Live => 'deployment.live',
            self::RolledBack => 'deployment.rolled_back',
            self::PreviewReady => 'preview.ready',
            self::ImportFinished => 'import.finished',
            self::ImportNeedsYou => 'import.needs_you',
            default => 'alert.'.$this->value,
        };
    }

    /**
     * Events a channel opts into; alerts reach every channel anyway.
     *
     * @return list<self>
     */
    public static function subscribable(): array
    {
        return [self::Live, self::RolledBack, self::PreviewReady, self::ImportFinished, self::ImportNeedsYou];
    }

    public function isSubscribable(): bool
    {
        return in_array($this, self::subscribable(), true);
    }

    /** Settings → Notifications: the channel's checkbox. */
    public function label(): string
    {
        return match ($this) {
            self::Fired => 'An alert starts',
            self::Repeated => 'An alert happens again',
            self::Resolved => 'An alert is resolved',
            self::Test => 'A test',
            self::Live => 'A deploy goes live',
            self::RolledBack => 'A deploy is rolled back',
            self::PreviewReady => 'A preview is ready',
            self::ImportFinished => 'An import finishes',
            self::ImportNeedsYou => 'An import needs input',
        };
    }

    /** One line under the checkbox. */
    public function description(): string
    {
        return match ($this) {
            self::Live => 'Production and other lasting environments, with the address.',
            self::RolledBack => 'launchroom put the previous version back because the new one failed after going live.',
            self::PreviewReady => 'The pull request’s preview address, once every service of it is live.',
            self::ImportFinished => 'Projects imported from another platform are running here, or what didn’t make it.',
            self::ImportNeedsYou => 'An import waits for an answer, an upload or a retry.',
            default => '',
        };
    }
}
