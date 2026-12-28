<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Names in a sentence: "web", "web and api", "web, api and worker",
 * "web, api and 3 more".
 */
final class NameList
{
    /**
     * @param  list<string>  $names
     */
    public static function of(array $names, string $empty = 'a service'): string
    {
        return match (true) {
            count($names) <= 1 => $names[0] ?? $empty,
            count($names) === 2 => "{$names[0]} and {$names[1]}",
            count($names) === 3 => "{$names[0]}, {$names[1]} and {$names[2]}",
            default => "{$names[0]}, {$names[1]} and ".(count($names) - 2).' more',
        };
    }
}
