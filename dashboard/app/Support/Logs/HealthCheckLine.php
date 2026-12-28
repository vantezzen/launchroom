<?php

declare(strict_types=1);

namespace App\Support\Logs;

/**
 * Whether a runtime line is an app's (or its web server's) request log of
 * launchroom's own health check, told by the user agent launchroomd probes
 * with (D178, `launchroom-health/1`). The log explorer hides all but the
 * errors among them until "Show health checks".
 */
final class HealthCheckLine
{
    public const string MARKER = 'launchroom-health/';

    public static function matches(string $text): bool
    {
        return stripos($text, self::MARKER) !== false;
    }
}
