<?php

declare(strict_types=1);

namespace App\Support\Imports;

use SensitiveParameter;

/**
 * A connection URL read from a variable value (docs/25 §3.3):
 * `scheme://user:password@host:port/path?query`, also in its JDBC form
 * (`jdbc:postgresql://host:5432/db?user=…&password=…`). Only single-host
 * URLs parse; anything else stays a literal. Holds source values, so it
 * is never serialized or printed.
 */
final readonly class ConnectionString
{
    private const string PATTERN = '~^(jdbc:)?([a-z][a-z0-9+.-]*)://(?:([^:@/?#]*)(?::([^@/?#]*))?@)?(\[[0-9a-f:.]+\]|[^:/?#@,\[\]]+)(?::([0-9]{1,5}))?(/[^?#]*)?(?:\?([^#]*))?(#.*)?$~iD';

    /** Query parameters dropped when a URL is rebuilt for a launchroom database: it is reached privately, without TLS or a replica set. */
    public const array DROPPED_QUERY = ['ssl', 'sslmode', 'tls', 'replicaset'];

    /**
     * @param  array<string, string>  $query  in order
     */
    private function __construct(
        public bool $jdbc,
        public string $scheme,
        #[SensitiveParameter] public ?string $user,
        #[SensitiveParameter] public ?string $password,
        public string $host,
        public ?int $port,
        public string $path,
        #[SensitiveParameter] public array $query,
    ) {}

    public static function parse(#[SensitiveParameter] string $value): ?self
    {
        if (preg_match(self::PATTERN, trim($value), $m) !== 1) {
            return null;
        }

        $query = [];

        foreach (($m[8] ?? '') === '' ? [] : explode('&', $m[8]) as $pair) {
            [$name, $item] = array_pad(explode('=', $pair, 2), 2, '');
            $query[rawurldecode($name)] = rawurldecode($item);
        }

        $port = ($m[6] ?? '') === '' ? null : (int) $m[6];

        return new self(
            jdbc: $m[1] !== '',
            scheme: strtolower($m[2]),
            user: $m[3] === '' ? null : rawurldecode($m[3]),
            password: $m[4] === '' ? null : rawurldecode($m[4]),
            host: strtolower(trim($m[5], '[]')),
            port: $port !== null && $port > 0 && $port <= 65535 ? $port : null,
            path: $m[7] ?? '',
            query: $query,
        );
    }

    /** The logical database named in the path (`/app2` → `app2`); null for none or a Redis index. */
    public function database(): ?string
    {
        $name = rawurldecode(ltrim($this->path, '/'));

        return $name === '' || preg_match('/^\d+$/', $name) === 1 || str_contains($name, '/') ? null : $name;
    }

    /** The JDBC form carries its login in the query. */
    public function login(): ?string
    {
        return $this->user ?? $this->query['user'] ?? null;
    }

    public function secret(): ?string
    {
        return $this->password ?? $this->query['password'] ?? null;
    }

    /** The same URL with another path (a logical database), for the copy's source URL. */
    public function withDatabase(string $database): string
    {
        $userinfo = $this->user === null ? '' : rawurlencode($this->user).($this->password === null ? '' : ':'.rawurlencode($this->password)).'@';
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;

        return ($this->jdbc ? 'jdbc:' : '').$this->scheme.'://'.$userinfo.$host.($this->port === null ? '' : ':'.$this->port)
            .'/'.rawurlencode($database).self::queryString($this->query);
    }

    /**
     * The same URL with query parameters added (or replaced), path kept.
     *
     * @param  array<string, string>  $add
     */
    public function withQuery(#[SensitiveParameter] array $add): string
    {
        // A password without a user (`redis://:secret@host`) keeps its empty user.
        $userinfo = $this->user === null && $this->password === null ? '' : rawurlencode($this->user ?? '').($this->password === null ? '' : ':'.rawurlencode($this->password)).'@';
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;

        return ($this->jdbc ? 'jdbc:' : '').$this->scheme.'://'.$userinfo.$host.($this->port === null ? '' : ':'.$this->port)
            .$this->path.self::queryString([...$this->query, ...$add]);
    }

    /**
     * @param  array<string, string>  $query
     */
    public static function queryString(#[SensitiveParameter] array $query): string
    {
        if ($query === []) {
            return '';
        }

        $pairs = [];

        foreach ($query as $name => $value) {
            // References keep their braces: launchroom resolves them before the app reads the value.
            $pairs[] = rawurlencode((string) $name).'='.(str_starts_with($value, '${{') ? $value : rawurlencode($value));
        }

        return '?'.implode('&', $pairs);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['scheme' => $this->scheme, 'host' => $this->host, 'port' => $this->port, 'user' => '[redacted]', 'password' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Connection strings cannot be serialized.');
    }
}
