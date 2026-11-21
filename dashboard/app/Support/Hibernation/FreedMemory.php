<?php

declare(strict_types=1);

namespace App\Support\Hibernation;

/**
 * Memory freed by hibernation in words (docs/24 §8.3): "about 180 MB",
 * rounded to 10 MB, and to 100 MB above 1 GB ("about 1.2 GB"). Pure.
 */
final class FreedMemory
{
    public static function text(int $mb): string
    {
        return 'about '.self::amount($mb);
    }

    public static function amount(int $mb): string
    {
        if ($mb >= 1000) {
            $gb = round($mb / 1024, 1);

            return rtrim(rtrim(number_format($gb, 1, '.', ''), '0'), '.').' GB';
        }

        return max(10, (int) round($mb / 10) * 10).' MB';
    }
}
