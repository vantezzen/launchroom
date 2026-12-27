<?php

declare(strict_types=1);

namespace App\Support\Servers;

/**
 * Disk sizes in sentences, by the dashboard's rounding rule (design-system
 * §3.3): one decimal under 10 GB, none from there.
 */
final class DiskSize
{
    public static function text(int $mb): string
    {
        $gb = $mb / 1024;

        return match (true) {
            $mb < 1024 => "{$mb} MB",
            $gb < 10 => number_format($gb, 1).' GB',
            default => round($gb).' GB',
        };
    }
}
