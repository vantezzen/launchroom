<?php

declare(strict_types=1);

namespace App\Support\Git;

/**
 * Pull request links from a git provider's API answer (FRONTEND-3): stored
 * and rendered as a link only when they are http(s) and on the provider's
 * own web origin, so a compromised or misbehaving git server can't put a
 * `javascript:` URL or another site behind "Open the pull request".
 */
final class PullRequestUrl
{
    private const int MAX_LENGTH = 2048;

    /** An http(s) URL, or null. */
    public static function http(?string $url): ?string
    {
        return $url !== null && strlen($url) <= self::MAX_LENGTH && preg_match('#^https?://[^/?\#\s]+(?:[/?\#]|$)#i', $url) === 1
            && preg_match('/[\s\x00-\x1f\x7f]/', $url) !== 1 && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    /** $url when it is an http(s) URL under $origin (`https://git.example.com`), else null. */
    public static function under(string $url, string $origin): ?string
    {
        $url = self::http($url);

        return $url !== null && str_starts_with(strtolower($url), strtolower(rtrim($origin, '/')).'/') ? $url : null;
    }
}
