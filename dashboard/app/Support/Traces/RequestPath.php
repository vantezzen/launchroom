<?php

declare(strict_types=1);

namespace App\Support\Traces;

/**
 * A request path the way the edge records it (docs/23 §2.1): no query
 * string, ids, UUIDs, hashes and long numbers as `:id`, at most 128 bytes.
 * A port of launchroomd's `traffic.NormalizePath`; the shared vectors in
 * `protocol/fixtures/v1/trace/paths.json` keep the copies equal. "Find a
 * request" uses it to match a typed address against the firewall's
 * recorded paths.
 */
final class RequestPath
{
    public const int MAX_BYTES = 128;

    private const string ID = ':id';

    private const int MAX_SEGMENT_BYTES = 64;

    private const string TRUNCATED = '/...';

    /** The normalised path, or null when $uri is neither a path nor an absolute URL. */
    public static function normalise(string $uri): ?string
    {
        $cut = strcspn($uri, '?#');
        $uri = substr($uri, 0, $cut);
        $scheme = strpos($uri, '://');

        if ($scheme !== false && $scheme > 0 && ! str_starts_with($uri, '/')) {
            $rest = substr($uri, $scheme + 3);
            $slash = strpos($rest, '/');

            if ($slash === false) {
                return '/';
            }

            $uri = substr($rest, $slash);
        }

        if (! str_starts_with($uri, '/')) {
            return null;
        }

        $out = '';

        foreach (explode('/', substr($uri, 1)) as $segment) {
            $segment = self::segment($segment);

            if (strlen($out) + 1 + strlen($segment) > self::MAX_BYTES - strlen(self::TRUNCATED)) {
                $out .= self::TRUNCATED;

                break;
            }

            $out .= '/'.$segment;
        }

        return $out;
    }

    private static function segment(string $segment): string
    {
        if ($segment === '') {
            return $segment;
        }

        if (strlen($segment) > self::MAX_SEGMENT_BYTES || preg_match('/^[\x21-\x7e]+$/D', $segment) !== 1 || str_contains($segment, '?') || str_contains($segment, '#')) {
            return self::ID;
        }

        if (self::idLike($segment)) {
            return self::ID;
        }

        $dot = strrpos($segment, '.');

        if ($dot !== false && $dot > 0 && strlen($segment) - $dot <= 6 && self::idLike(substr($segment, 0, $dot))) {
            return self::ID.substr($segment, $dot);
        }

        return $segment;
    }

    private static function idLike(string $s): bool
    {
        if ($s === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $s) !== 1) {
            return false;
        }

        $length = strlen($s);
        $digits = preg_match_all('/[0-9]/', $s);
        $letters = preg_match_all('/[A-Za-z]/', $s);
        $hex = preg_match_all('/[0-9a-fA-F]/', $s);
        preg_match_all('/[a-z]+/', $s, $runs);
        $longestLowerRun = max([0, ...array_map(strlen(...), $runs[0])]);

        return match (true) {
            $digits === $length => true,
            preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $s) === 1 => true,
            $length >= 16 && $hex === $length => true,
            $length >= 16 && $digits > 0 && $letters > 0 && $longestLowerRun < 5 => true,
            default => false,
        };
    }
}
