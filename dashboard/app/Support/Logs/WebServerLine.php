<?php

declare(strict_types=1);

namespace App\Support\Logs;

/**
 * Whether a runtime line comes from the web server inside the app's image
 * (FrankenPHP or Caddy, nginx, Apache, PHP-FPM) rather than from the app
 * (U42, D125). Their start-up notes and warnings ("automatic HTTPS is
 * completely disabled", "HTTP/3 skipped because it requires TLS", "fpm is
 * running") alarm people who never configured a web server, so the log
 * explorer tags them "web server" and keeps all but their errors behind
 * "Show web server messages".
 *
 * Kept narrow on purpose: the app's own output never matches. FrankenPHP
 * forwards PHP's output through Caddy's `http.handlers.php` logger; that is
 * the app talking and stays visible.
 */
final class WebServerLine
{
    /** Caddy loggers (and FrankenPHP's own); `http.handlers.php` is excluded below. */
    private const string CADDY_LOGGER = '/^(http|tls|admin|pki|caddy|frankenphp|events|watcher)(\.|$)/';

    /** Caddy's start-up lines without a logger. */
    private const array CADDY_MESSAGES = [
        'using config from file', 'adapted config to JSON', 'using adjacent Caddyfile', 'autosaved config',
        'serving initial configuration', 'Caddyfile input is not formatted', 'shutting down apps, then terminating',
    ];

    private const array PATTERNS = [
        // Caddy's console format: "2026/11/22 15:35:37.123 WARN http.auto_https …".
        '/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}\.\d{3}\s+(DEBUG|INFO|WARN|ERROR)\s+(http|tls|admin|pki|frankenphp)[.\s]/',
        '/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}\.\d{3}\s+(INFO|WARN)\s+(using config from file|adapted config to JSON|Caddyfile input is not formatted)/',
        // nginx's error log: "2026/11/22 15:35:37 [notice] 7#7: start worker processes".
        '/^\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2} \[[a-z]+\] \d+#\d+: /',
        // The official nginx image's entrypoint scripts.
        '/^\/docker-entrypoint\.(sh|d)\b|^\d{2}-[\w-]+\.(sh|envsh): /',
        // Apache httpd: "AH00558: apache2: Could not reliably determine …", "[Sat Nov 22 …] [mpm_prefork:notice] [pid 1]".
        '/^AH\d{5}: |^\[\w{3} \w{3} \d{1,2} [\d:.]+ \d{4}\] \[[\w:]+\] \[pid \d+/',
        // PHP-FPM's master: "[22-Nov-2026 15:35:37] NOTICE: fpm is running, pid 1".
        '/^(\[\d{2}-\w{3}-\d{4} [\d:.]+\] )?(NOTICE|WARNING): (fpm is running|ready to handle connections|systemd monitor|\[pool )/',
    ];

    public static function matches(string $text): bool
    {
        $plain = ltrim((string) preg_replace('/\e\[[0-9;]*m/', '', $text));

        if (str_starts_with($plain, '{')) {
            return self::caddyJson($plain);
        }

        return array_any(self::PATTERNS, static fn (string $pattern): bool => preg_match($pattern, $plain) === 1);
    }

    private static function caddyJson(string $plain): bool
    {
        $json = json_decode($plain, true);

        // Caddy's JSON log always carries a numeric `ts` and a `msg`.
        if (! is_array($json) || ! is_numeric($json['ts'] ?? null) || ! is_string($json['msg'] ?? null)) {
            return false;
        }

        $logger = $json['logger'] ?? null;

        if (is_string($logger)) {
            return ! str_starts_with($logger, 'http.handlers.php') && preg_match(self::CADDY_LOGGER, $logger) === 1;
        }

        return array_any(self::CADDY_MESSAGES, static fn (string $message): bool => str_starts_with($json['msg'], $message));
    }
}
