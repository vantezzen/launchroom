<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * The domains a container is served under when the user runs their own
 * proxy in front of plain Docker (Portainer, docs/25 §2.4): Traefik
 * router labels (`traefik.http.routers.<r>.rule=Host(`a`) || Host(`b`)`,
 * an optional `PathPrefix`, the service's
 * `loadbalancer.server.port`), caddy-docker-proxy's `caddy` label and
 * nginx-proxy's `VIRTUAL_HOST`/`VIRTUAL_PORT` variables. Pure.
 *
 * What launchroom doesn't carry over is listed in `$middlewares`
 * (Traefik middlewares other than an https redirect), `$basicAuth`
 * (a basicauth middleware, its users are hashes) and `$unread`
 * (rules without a Host, `HostRegexp`).
 */
final readonly class ProxyLabels
{
    /** Hosts read at most per container. */
    public const int MAX_HOSTS = 64;

    /**
     * @param  list<array{host: string, path: ?string}>  $domains
     * @param  list<string>  $middlewares
     * @param  list<string>  $unread
     */
    public function __construct(
        public array $domains = [],
        public ?int $port = null,
        public array $middlewares = [],
        public bool $basicAuth = false,
        public array $unread = [],
    ) {}

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $env  the container's variables (nginx-proxy reads them)
     */
    public static function read(array $labels, array $env = []): self
    {
        $domains = [];
        $middlewares = [];
        $unread = [];
        $basicAuth = false;
        $port = null;
        $enabled = strtolower($labels['traefik.enable'] ?? 'true') !== 'false';

        foreach ($labels as $key => $value) {
            if (! $enabled) {
                break;
            }

            if (preg_match('/^traefik\.http\.routers\.([^.]+)\.rule$/', $key) === 1) {
                $hosts = self::hosts($value);

                if ($hosts === [] || str_contains($value, 'HostRegexp')) {
                    $unread[] = $value;
                }

                $path = preg_match('/PathPrefix\(\s*[`"\']([^`"\']+)[`"\']\s*\)/', $value, $m) === 1 && $m[1] !== '/' ? $m[1] : null;

                foreach ($hosts as $host) {
                    $domains[] = ['host' => $host, 'path' => $path];
                }
            } elseif (preg_match('/^traefik\.http\.services\.[^.]+\.loadbalancer\.server\.port$/', $key) === 1 && ctype_digit(trim($value))) {
                $port ??= (int) trim($value);
            } elseif (preg_match('/^traefik\.http\.middlewares\.([^.]+)\.([a-z]+)\./i', $key, $m) === 1) {
                $kind = strtolower($m[2]);
                $basicAuth = $basicAuth || in_array($kind, ['basicauth', 'digestauth'], true);

                if (! in_array($kind, ['redirectscheme', 'basicauth', 'digestauth'], true)) {
                    $middlewares[] = $m[1];
                }
            }
        }

        // caddy-docker-proxy: `caddy: example.com www.example.com` (or a list per `caddy_0`), `caddy.reverse_proxy: {{upstreams 8080}}`.
        foreach ($labels as $key => $value) {
            if (preg_match('/^caddy(_\d+)?$/', $key) === 1) {
                foreach (preg_split('/[\s,]+/', $value) ?: [] as $host) {
                    if (($host = self::host($host)) !== null) {
                        $domains[] = ['host' => $host, 'path' => null];
                    }
                }
            } elseif (preg_match('/^caddy(_\d+)?\.reverse_proxy$/', $key) === 1 && preg_match('/upstreams\s+(\d+)/', $value, $m) === 1) {
                $port ??= (int) $m[1];
            }
        }

        // nginx-proxy: VIRTUAL_HOST=a.example.com,b.example.com, VIRTUAL_PORT=8080, VIRTUAL_PATH=/api.
        foreach (explode(',', $env['VIRTUAL_HOST'] ?? '') as $host) {
            if (($host = self::host($host)) !== null) {
                $path = trim($env['VIRTUAL_PATH'] ?? '');
                $domains[] = ['host' => $host, 'path' => $path === '' || $path === '/' ? null : $path];
            }
        }

        if (isset($env['VIRTUAL_PORT']) && ctype_digit(trim($env['VIRTUAL_PORT']))) {
            $port ??= (int) trim($env['VIRTUAL_PORT']);
        }

        $unique = [];

        foreach ($domains as $domain) {
            $unique[$domain['host'].'|'.$domain['path']] = $domain;
        }

        return new self(
            domains: array_slice(array_values($unique), 0, self::MAX_HOSTS),
            port: $port !== null && $port > 0 && $port < 65536 ? $port : null,
            middlewares: array_values(array_unique($middlewares)),
            basicAuth: $basicAuth,
            unread: array_values(array_unique($unread)),
        );
    }

    /**
     * Every `Host(...)` of a Traefik rule: `Host(`a`) || Host(`b`)`, and v1's `Host(`a`, `b`)`.
     *
     * @return list<string>
     */
    private static function hosts(string $rule): array
    {
        $hosts = [];

        if (preg_match_all('/(?<![A-Za-z])Host\(([^)]*)\)/', $rule, $matches) > 0) {
            foreach ($matches[1] as $arguments) {
                foreach (explode(',', $arguments) as $argument) {
                    if (($host = self::host(trim($argument, " \t`\"'"))) !== null) {
                        $hosts[] = $host;
                    }
                }
            }
        }

        return $hosts;
    }

    /** A plain host name (`*` and placeholders are not), lowercased. */
    private static function host(string $value): ?string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('#^https?://#', '', $value) ?? $value;
        $value = rtrim(explode('/', $value, 2)[0], '.');

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $value) === 1 ? $value : null;
    }
}
