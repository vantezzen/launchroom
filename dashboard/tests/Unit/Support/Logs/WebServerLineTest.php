<?php

declare(strict_types=1);

use App\Support\Logs\WebServerLine;

/*
| Lines of the web server inside an app's image (U42, D125): tagged
| "web server" and hidden behind a toggle unless they are errors. The app's
| own output never matches, including PHP output FrankenPHP forwards.
*/

test('web server lines are recognised', function (string $line): void {
    expect(WebServerLine::matches($line))->toBeTrue();
})->with([
    'caddy json, logger' => '{"level":"info","ts":1795362170.62,"logger":"http.auto_https","msg":"automatic HTTPS is completely disabled for server","server_name":"srv0"}',
    'caddy json, tls' => '{"level":"info","ts":1795362170.69,"logger":"tls","msg":"cleaning storage unit"}',
    'caddy json, no logger' => '{"level":"info","ts":1795362170.62,"msg":"using config from file","file":"/Caddyfile"}',
    'caddy json, unformatted' => '{"level":"warn","ts":1795362170.62,"msg":"Caddyfile input is not formatted; run \'caddy fmt --overwrite\' to fix inconsistencies","adapter":"caddyfile"}',
    'frankenphp start' => '{"level":"info","ts":1795362170.68,"logger":"frankenphp","msg":"FrankenPHP started 🐘","php_version":"8.4.28"}',
    'caddy access log' => '{"level":"info","ts":1795363490.93,"logger":"http.log.access.log0","msg":"handled request","request":{"method":"GET"}}',
    'caddy console' => '2026/11/22 15:35:37.123 WARN    http    HTTP/3 skipped because it requires TLS',
    'caddy console, no logger' => '2026/11/22 15:35:37.123 WARN    Caddyfile input is not formatted; run \'caddy fmt --overwrite\'',
    'nginx notice' => '2026/11/22 15:35:37 [notice] 7#7: start worker processes',
    'nginx entrypoint' => '/docker-entrypoint.sh: Configuration complete; ready for start up',
    'nginx entrypoint script' => '10-listen-on-ipv6-by-default.sh: info: Enabled listen on IPv6 in /etc/nginx/conf.d/default.conf',
    'apache' => 'AH00558: apache2: Could not reliably determine the server\'s fully qualified domain name',
    'apache error log' => '[Sat Nov 22 15:35:37.123456 2026] [mpm_prefork:notice] [pid 1] AH00163: Apache/2.4.62 configured',
    'php-fpm' => '[22-Nov-2026 15:35:37] NOTICE: fpm is running, pid 1',
    'php-fpm ready' => '[22-Nov-2026 15:35:37] NOTICE: ready to handle connections',
    'ansi colours' => "\e[33m2026/11/22 15:35:37 [warn] 7#7: the \"user\" directive makes sense only if the master process runs with super-user privileges\e[0m",
]);

test('the app\'s own lines are not', function (string $line): void {
    expect(WebServerLine::matches($line))->toBeFalse();
})->with([
    'php through frankenphp' => '{"level":"error","ts":1795363153.12,"logger":"http.handlers.php","msg":"PHP Fatal error:  Maximum execution time of 30 seconds exceeded"}',
    'zap app log' => '{"level":"info","ts":1795363153.12,"caller":"main.go:42","msg":"listening on :8080"}',
    'pino' => '{"level":30,"time":1795363153120,"msg":"request completed"}',
    'laravel' => '[2026-11-22 15:35:37] production.ERROR: SQLSTATE[08006] connection refused',
    'express' => 'Server listening on port 3000',
    'morgan access log' => '10.0.0.1 - - [22/Nov/2026:15:35:37 +0000] "GET / HTTP/1.1" 200 512',
    'not json' => '{not json at all}',
]);
