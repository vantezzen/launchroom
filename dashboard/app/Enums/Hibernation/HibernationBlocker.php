<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * Why a service (or a preview) can't hibernate (docs/24 §3.2), in the order
 * they are checked. The setting shows the first with its fix.
 */
enum HibernationBlocker: string
{
    case NoDomain = 'no_domain';
    case ServerUnsupported = 'server_unsupported';
    case OtherServer = 'other_server';
    case SeveralEdges = 'several_edges';
    case PrivateConsumers = 'private_consumers';
    case SlowStart = 'slow_start';
    case Scheduler = 'scheduler';
    /** Served by the edge from its files (D149): nothing runs that could sleep. */
    case StaticSite = 'static_site';

    /** Where the fix is, and its words; null when there is nothing to fix. */
    public function fix(): ?HibernationFix
    {
        return match ($this) {
            self::StaticSite => null,
            self::NoDomain => HibernationFix::Domains,
            self::ServerUnsupported => HibernationFix::UpdateServers,
            self::OtherServer, self::SeveralEdges => HibernationFix::Scaling,
            self::PrivateConsumers => HibernationFix::Canvas,
            self::SlowStart => HibernationFix::HealthCheck,
            self::Scheduler => HibernationFix::Confirm,
        };
    }
}
