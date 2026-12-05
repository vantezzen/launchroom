<?php

declare(strict_types=1);

namespace App\Enums\Alerts;

/**
 * What a delivery tells a channel (docs/15 §3.3, webhook `type`). Besides
 * alerts, a channel can subscribe to good news about deployments
 * ({@see self::subscribable()}, `alert_channels.events`, D124): those
 * deliveries name a deployment, not an alert.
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

    /** The webhook event type (`alert.fired`, `deployment.live`, …). */
    public function type(): string
    {
        return match ($this) {
            self::Live => 'deployment.live',
            self::RolledBack => 'deployment.rolled_back',
            self::PreviewReady => 'preview.ready',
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
        return [self::Live, self::RolledBack, self::PreviewReady];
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
        };
    }

    /** One line under the checkbox. */
    public function description(): string
    {
        return match ($this) {
            self::Live => 'Production and other lasting environments, with the address.',
            self::RolledBack => 'launchroom put the previous version back because the new one failed after going live.',
            self::PreviewReady => 'The pull request’s preview address, once every service of it is live.',
            default => '',
        };
    }
}
