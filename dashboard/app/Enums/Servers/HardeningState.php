<?php

declare(strict_types=1);

namespace App\Enums\Servers;

/**
 * One measure of a server's basic hardening as launchroomd sees it
 * (Report.host.health.hardening, D164).
 */
enum HardeningState: string
{
    /** Its service runs on the host. */
    case On = 'on';
    /** launchroomd sees the host's services and this one isn't among them. */
    case Off = 'off';
    /** launchroomd can't tell (security updates outside Debian and Ubuntu). */
    case Unknown = 'unknown';
}
