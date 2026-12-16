<?php

declare(strict_types=1);

namespace App\Support\OAuth;

use App\Support\Origin;

/**
 * Where an authorization answer may go (docs/16 §7.7, docs/09 R62): an https
 * URL, a loopback http URL of an app on the person's computer, or an app's
 * own URL scheme (`cursor://…`). Compared exactly, except the port of a
 * loopback URL, which such an app picks when it starts (RFC 8252 §7.3).
 */
final class RedirectUri
{
    public const int MAX_LENGTH = 500;

    /** Schemes a browser runs, or opens as something other than an app. */
    private const array REFUSED_SCHEMES = [
        'about', 'blob', 'chrome', 'data', 'file', 'filesystem', 'ftp', 'intent', 'jar', 'javascript',
        'mailto', 'resource', 'sms', 'tel', 'vbscript', 'view-source', 'ws', 'wss',
    ];

    public static function isAllowed(string $uri): bool
    {
        if (strlen($uri) > self::MAX_LENGTH || preg_match('/^[\x21-\x7e]+$/D', $uri) !== 1 || str_contains($uri, '#') || str_contains($uri, '\\')) {
            return false;
        }

        $parts = parse_url($uri);

        if (! is_array($parts) || ! isset($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'] ?? '';

        return match ($scheme) {
            'https' => $host !== '',
            'http' => Origin::isLoopback($host),
            default => ! in_array($scheme, self::REFUSED_SCHEMES, true),
        };
    }

    public static function matches(string $registered, string $given): bool
    {
        return $registered === $given
            || (self::isLoopback($registered) && self::isLoopback($given) && self::withoutPort($registered) === self::withoutPort($given));
    }

    /**
     * An app on the person's own computer, waiting on a local port.
     */
    public static function isLoopback(string $uri): bool
    {
        return in_array(strtolower((string) parse_url($uri, PHP_URL_SCHEME)), ['http', 'https'], true)
            && Origin::isLoopback((string) Origin::host($uri));
    }

    /**
     * @param  array<string, string>  $params
     */
    public static function with(string $uri, array $params): string
    {
        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($params);
    }

    private static function withoutPort(string $uri): string
    {
        return (string) preg_replace('#^(https?://(?:\[[^\]]*\]|[^/:?]*)):\d*#i', '$1', $uri);
    }
}
