<?php

declare(strict_types=1);

namespace App\Support\Json;

/**
 * Whether two JSON texts hold the same document: key order and spacing don't
 * count (Postgres changes both in `jsonb`), types and list order do.
 */
final class JsonDocuments
{
    public static function same(string $a, string $b): bool
    {
        return $a === $b || self::equal(json_decode($a, true, flags: JSON_THROW_ON_ERROR), json_decode($b, true, flags: JSON_THROW_ON_ERROR));
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }

        return count($a) === count($b)
            && array_all($a, static fn (mixed $value, int|string $key): bool => array_key_exists($key, $b) && self::equal($value, $b[$key]));
    }
}
