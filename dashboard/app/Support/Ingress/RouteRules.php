<?php

declare(strict_types=1);

namespace App\Support\Ingress;

use App\Exceptions\DomainRuleViolation;
use App\Support\Hostname;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use App\Support\RemoteAccess\AccessPrefix;

/**
 * The grammar of typed routing rules (D126-D128, docs/05 §5, docs/09 rule
 * 5): what a user may put into a redirect target, a path prefix, a response
 * header or an allow-list. launchroomd checks the same grammar
 * (`state.RouteSpec.validate`), so a value refused here is refused there.
 * Every method returns the canonical value, or null when it isn't allowed.
 */
final class RouteRules
{
    /**
     * Response headers a domain may never set, lowercase (vocabulary
     * `deniedResponseHeaders`): cookies, hop-by-hop and framing headers,
     * what the proxy owns, and launchroom's own `X-Launchroom-*`.
     */
    public const array DENIED_HEADERS = [
        'connection',
        'content-encoding',
        'content-length',
        'content-type',
        'date',
        'host',
        'keep-alive',
        'location',
        'proxy-authenticate',
        'proxy-authorization',
        'proxy-connection',
        'set-cookie',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
        'x-request-id',
    ];

    public const string DENIED_HEADER_PREFIX = 'x-launchroom-';

    private const string HEADER_NAME = '/^[A-Za-z0-9-]{1,64}$/D';

    /**
     * "/api/" → "/api". Refuses `.`/`..` segments, empty segments and
     * characters outside the grammar.
     */
    public static function pathPrefix(string $value): ?string
    {
        $value = trim($value);

        if (strlen($value) > 1) {
            $value = rtrim($value, '/');
        }

        if (strlen($value) > 128 || preg_match(Grammar::ROUTE_PATH_PREFIX, $value) !== 1) {
            return null;
        }

        foreach (explode('/', substr($value, 1)) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $value;
    }

    /**
     * An absolute http(s) URL on a valid hostname, without `{`/`}` (Caddy
     * placeholders) or a fragment. With `$keepPath` a trailing slash is
     * dropped, so the request's path doesn't start with two of them.
     */
    public static function redirectUrl(string $value, bool $keepPath = false): ?string
    {
        $value = trim($value);

        if (preg_match('#^(https?)://([^/:?]+)(.*)$#iD', $value, $parts) !== 1) {
            return null;
        }

        $host = Hostname::normalize($parts[2]);
        $value = strtolower($parts[1]).'://'.$host.$parts[3];

        if ($keepPath && str_ends_with($value, '/') && $parts[3] !== '') {
            $value = rtrim($value, '/');
        }

        // The request's path and query are appended: the target can't have a query of its own.
        if ($keepPath && str_contains($value, '?')) {
            return null;
        }

        if (strlen($value) > 2048 || ! Hostname::isValid($host) || preg_match(Grammar::REDIRECT_URL, $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * The host a redirect URL points at (to refuse redirect loops).
     */
    public static function redirectHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : null;
    }

    /**
     * A header name by the grammar, never on the deny-list. Returns the
     * name as typed (header names are case-insensitive).
     */
    public static function headerName(string $value): ?string
    {
        $value = trim($value);

        return preg_match(self::HEADER_NAME, $value) === 1 && ! self::deniedHeader($value) ? $value : null;
    }

    public static function deniedHeader(string $name): bool
    {
        $name = strtolower($name);

        return in_array($name, self::DENIED_HEADERS, true) || str_starts_with($name, self::DENIED_HEADER_PREFIX);
    }

    /**
     * A header value: no `{`/`}` (Caddy would expand placeholders such as
     * {env.*}), no control characters except tab, at most 1024 bytes.
     */
    public static function headerValue(string $value): ?string
    {
        $value = trim($value);

        return strlen($value) <= Limits::HEADER_VALUE_BYTES
            && ! str_contains($value, '{')
            && ! str_contains($value, '}')
            && preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 1
            ? $value : null;
    }

    /**
     * An allow-list entry ("203.0.113.7" → "203.0.113.7/32"): the access
     * allow-list grammar of docs/09 R39.
     */
    public static function allowedRange(string $value): ?string
    {
        return AccessPrefix::normalize($value);
    }

    /**
     * Protection exceptions (D128): canonical, unique path prefixes, at most
     * the protocol limit. Throws a DomainRuleViolation on `$field`.
     *
     * @param  array<int, string>  $exceptions
     * @return list<string>
     */
    public static function exceptions(array $exceptions, string $field = 'exceptions'): array
    {
        if (count($exceptions) > Limits::PROTECTION_EXCEPTIONS) {
            throw DomainRuleViolation::on($field, 'At most '.Limits::PROTECTION_EXCEPTIONS.' paths.');
        }

        $out = [];

        foreach (array_values($exceptions) as $i => $exception) {
            $prefix = self::pathPrefix($exception);

            if ($prefix === null) {
                throw DomainRuleViolation::on("{$field}.{$i}", 'Start with / and use letters, digits, dots, dashes, underscores and tildes, such as /api/webhooks.');
            }

            // Caddy matches paths case-insensitively: the first spelling stays.
            $out[strtolower($prefix)] ??= $prefix;
        }

        return array_values($out);
    }
}
