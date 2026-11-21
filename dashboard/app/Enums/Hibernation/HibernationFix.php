<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * The fix a hibernation blocker links to (docs/24 §13.1).
 */
enum HibernationFix: string
{
    case Domains = 'domains';
    case UpdateServers = 'update_servers';
    case Scaling = 'scaling';
    case Canvas = 'canvas';
    case HealthCheck = 'health_check';
    case Confirm = 'confirm';

    public function label(): string
    {
        return match ($this) {
            self::Domains => 'Add a domain',
            self::UpdateServers => 'Open servers',
            self::Scaling => 'Open scaling',
            self::Canvas => 'Open canvas',
            self::HealthCheck => 'Open health check',
            self::Confirm => 'Hibernate anyway',
        };
    }
}
