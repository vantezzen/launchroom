<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Data\Imports\SourceGit;

/**
 * Small pure helpers every reader shares: database versions and flavours
 * from an image reference, connection URLs, generated hostnames and JSON
 * field access that tolerates other platform versions.
 */
final class SourceValues
{
    /** Hostname suffixes the platforms hand out as their own addresses (dropped on import). */
    public const array GENERATED_SUFFIXES = ['.traefik.me', '.sslip.io', '.nip.io', '.up.railway.app', '.railway.app'];

    /**
     * The engine version an image runs: the tag's leading number
     * (`postgres:17-alpine` → `17`, `ghcr.io/railwayapp-templates/postgres-ssl:16.4` → `16.4`,
     * `pgvector/pgvector:pg17` → `17`), null for `latest` or no tag.
     */
    public static function version(?string $image): ?string
    {
        if ($image === null) {
            return null;
        }

        $reference = explode('@', $image, 2)[0];
        $slash = strrpos($reference, '/');
        $colon = strrpos($reference, ':');

        if ($colon === false || ($slash !== false && $colon < $slash)) {
            return null;
        }

        return preg_match('/^[a-z]*?(\d+(?:\.\d+){0,2})/i', substr($reference, $colon + 1), $m) === 1 ? $m[1] : null;
    }

    /** The extension a Postgres image is built for, by its name. */
    public static function flavour(?string $image): ?string
    {
        $name = strtolower(explode(':', explode('@', (string) $image, 2)[0], 2)[0]);

        return match (true) {
            str_contains($name, 'pgvector') => 'pgvector',
            str_contains($name, 'postgis') => 'postgis',
            str_contains($name, 'timescale') => 'timescaledb',
            default => null,
        };
    }

    /** `scheme://user:password@host:port/database?query`, every part encoded. */
    public static function url(string $scheme, ?string $user, ?string $password, string $host, ?int $port, ?string $database = null, string $query = ''): string
    {
        $userinfo = $user === null || $user === '' ? '' : rawurlencode($user).($password === null || $password === '' ? '' : ':'.rawurlencode($password)).'@';

        return $scheme.'://'.$userinfo.$host.($port === null ? '' : ':'.$port).'/'.($database === null ? '' : rawurlencode($database)).($query === '' ? '' : '?'.$query);
    }

    public static function generated(string $hostname, ?string $wildcard = null): bool
    {
        $hostname = strtolower($hostname);

        return array_any([...self::GENERATED_SUFFIXES, ...($wildcard === null || $wildcard === '' ? [] : ['.'.ltrim($wildcard, '.')])], fn (string $suffix): bool => str_ends_with($hostname, $suffix));
    }

    /**
     * A string field of a decoded answer, trimmed; null when missing, empty or not a scalar.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function string(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function int(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    public static function bool(array $row, string $key): bool
    {
        return ($row[$key] ?? false) === true;
    }

    /**
     * A list of objects of a decoded answer (anything else is skipped).
     *
     * @param  array<array-key, mixed>  $row
     * @return list<array<array-key, mixed>>
     */
    public static function rows(array $row, string $key): array
    {
        $value = $row[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * An object of a decoded answer, or [] when missing.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public static function object(array $row, string $key): array
    {
        $value = $row[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * A command with its arguments as one shell string (`node server.js --port 3000`):
     * the command stays as written, arguments are quoted where a shell would split them.
     *
     * @param  array<array-key, mixed>  $args
     */
    public static function command(?string $command, array $args = []): ?string
    {
        $parts = $command === null || trim($command) === '' ? [] : [trim($command)];

        foreach ($args as $arg) {
            if (is_string($arg) && $arg !== '') {
                $parts[] = preg_match('~^[A-Za-z0-9_@%+=:,./-]+$~', $arg) === 1 ? $arg : "'".str_replace("'", "'\\''", $arg)."'";
            }
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /** The host of a URL or `host:port`, lowercased; null when there is none. */
    public static function host(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $host = parse_url(str_contains($value, '://') ? $value : 'x://'.$value, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower(trim($host, '[]')) : null;
    }

    /**
     * A repository URL as launchroom's git connections name it: GitHub,
     * GitLab and Bitbucket as `owner/name`, any other git server by its
     * URL without credentials.
     */
    public static function git(string $url, ?string $branch, string $rootDirectory): SourceGit
    {
        $url = trim($url);
        $branch = $branch === null || trim($branch) === '' ? null : trim($branch);

        if (preg_match('#^(?:https?://(?:[^@/]+@)?|ssh://(?:[^@/]+@)?|[^@/]+@)(github\.com|gitlab\.com|bitbucket\.org)[:/](.+?)(?:\.git)?/?$#i', $url, $m) === 1) {
            $provider = match (strtolower($m[1])) {
                'github.com' => 'github',
                'gitlab.com' => 'gitlab',
                default => 'bitbucket',
            };

            return new SourceGit($provider, $m[2], $branch, $rootDirectory);
        }

        // Another git server: its URL, without a user or password the platform keeps for pulling.
        $clean = preg_replace('#^([a-z][a-z0-9+.-]*://)[^@/]+@#i', '$1', $url) ?? $url;

        return new SourceGit('git', $clean, $branch, $rootDirectory);
    }
}
