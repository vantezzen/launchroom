<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\ImportItemState;
use Illuminate\Support\Number;

/**
 * How long Copy latest data takes (D145, docs/25 §6.5), said before the
 * user starts it: the final copy reads the same database again, so the
 * first copy's measured time is the estimate ("The first copy took 6 min
 * for 4.2 GB, so the final copy takes about as long."). Null when the
 * first copy left no measurement (an older launchroomd, an upload).
 */
final class CopyEstimate
{
    public static function sentence(ImportItemState $state): ?string
    {
        if ($state->firstCopyMs === null) {
            return null;
        }

        $size = $state->firstCopyBytes !== null && $state->firstCopyBytes > 0 ? Number::fileSize($state->firstCopyBytes, 1) : null;
        $count = self::count($state);
        $what = match (true) {
            $size !== null && $count !== null => " for {$size} ({$count})",
            $size !== null => " for {$size}",
            $count !== null => " for {$count}",
            default => '',
        };

        return 'The first copy took '.self::duration($state->firstCopyMs).$what.', so the final copy takes about as long.';
    }

    /**
     * What happens while it runs, for the confirmation and the row: the
     * apps here wait, and writes at the source after the copy started are
     * not carried over.
     */
    public static function consequence(string $sourceLabel): string
    {
        return "Its apps here show a maintenance page until the copy is in. Writes made on {$sourceLabel} after the copy starts are lost, so stop the app there first.";
    }

    /** "under a minute", "6 min", "1 h 20 min". */
    public static function duration(int $ms): string
    {
        $minutes = (int) round($ms / 60_000);

        return match (true) {
            $ms < 60_000 => 'under a minute',
            $minutes < 60 => "{$minutes} min",
            $minutes % 60 === 0 => intdiv($minutes, 60).' h',
            default => intdiv($minutes, 60).' h '.($minutes % 60).' min',
        };
    }

    /** "1.2 million rows", "840 keys" or null. */
    private static function count(ImportItemState $state): ?string
    {
        [$n, $unit] = match (true) {
            $state->firstCopyRows !== null && $state->firstCopyRows > 0 => [$state->firstCopyRows, 'row'],
            $state->firstCopyKeys !== null && $state->firstCopyKeys > 0 => [$state->firstCopyKeys, 'key'],
            default => [0, ''],
        };

        if ($n === 0) {
            return null;
        }

        $number = $n >= 1_000_000 ? Number::forHumans($n, 1) : Number::format($n);

        return "{$number} {$unit}".($n === 1 ? '' : 's');
    }
}
