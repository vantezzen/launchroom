<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\UnsupportedFeature;
use App\Support\Imports\SealedValues;

/**
 * Databases a hosted app reaches through its variables (Vercel Marketplace
 * stores, a Neon, Supabase or Upstash database the user connected): their
 * connection strings are the copy's source (docs/25 §4, data path `url`).
 *
 * A variable belongs to a database when the platform marks it (Vercel's
 * `contentHint` with a store id) or its value is a Postgres or Redis URL at
 * a known provider. The dump uses a direct connection (Neon's `-pooler`
 * host and Supabase's transaction pooler on 6543 can't run pg_dump), and
 * every host seen becomes a hostname, so the planner links the variables
 * to the imported database. Values are only revealed here, never kept.
 */
final class HostedDatabases
{
    /** Host suffixes of database providers reachable from the internet => name. */
    public const array PROVIDERS = [
        '.neon.tech' => 'neon',
        '.supabase.co' => 'supabase',
        '.supabase.com' => 'supabase',
        '.upstash.io' => 'upstash',
        '.prisma.io' => 'prisma',
        '.nile.dev' => 'nile',
        '.aivencloud.com' => 'aiven',
    ];

    /** Variable keys of Upstash's REST API (not the Redis protocol). */
    private const array REST_KEYS = ['KV_REST_API_URL', 'UPSTASH_REDIS_REST_URL'];

    /**
     * @param  list<SourceVariable>  $variables  one environment's readable and unreadable variables
     * @param  array<string, array{storeId: string, type: string}>  $hints  key => the platform's marker (Vercel `contentHint`)
     * @param  string  $suffix  appended to refs outside production (`@<environment>`)
     * @return array{databases: list<SourceDatabase>, notes: list<SourceUnsupported>}
     */
    public static function detect(array $variables, array $hints, SealedValues $values, string $suffix = '', ?DataUnlock $secretUnlock = DataUnlock::SecretConnectionString): array
    {
        /** @var array<string, list<array{key: string, type: string, url: array<string, mixed>|null, raw: string|null}>> $groups */
        $groups = [];
        $engines = [];

        foreach ($variables as $variable) {
            $hint = $hints[$variable->key] ?? null;
            $type = $hint['type'] ?? '';
            $raw = $variable->readable ? $values->reveal($variable->value) : null;
            $url = $raw === null ? null : self::parse($raw);
            $scheme = is_string($url['scheme'] ?? null) ? strtolower($url['scheme']) : '';
            $engine = match (true) {
                str_starts_with($type, 'postgres'), in_array($scheme, ['postgres', 'postgresql'], true) => SourceDatabaseEngine::Postgres,
                $type === 'redis-url', in_array($scheme, ['redis', 'rediss'], true) => SourceDatabaseEngine::Redis,
                default => null,
            };

            if ($engine === null) {
                continue;
            }

            $host = is_string($url['host'] ?? null) ? strtolower($url['host']) : null;
            $provider = self::provider($host);
            $key = match (true) {
                $hint !== null => 'store:'.$hint['storeId'],
                $provider !== null && $host !== null && in_array($scheme, ['postgres', 'postgresql', 'redis', 'rediss'], true) => $engine->value.':'.self::direct($host).'/'.ltrim(is_string($url['path'] ?? null) ? $url['path'] : '', '/'),
                default => null,
            };

            if ($key === null) {
                continue;
            }

            $groups[$key][] = ['key' => $variable->key, 'type' => $type, 'url' => in_array($scheme, ['postgres', 'postgresql', 'redis', 'rediss'], true) ? $url : null, 'raw' => $raw];
            $engines[$key] = ($engines[$key] ?? null) === SourceDatabaseEngine::Postgres ? SourceDatabaseEngine::Postgres : $engine;
        }

        $databases = [];
        $notes = [];
        $names = [];

        foreach ($groups as $key => $rows) {
            $databases[] = self::database($key.$suffix, $engines[$key], $rows, $values, $secretUnlock, $names);
        }

        $keys = array_map(static fn (SourceVariable $variable): string => $variable->key, $variables);

        if (array_intersect(self::REST_KEYS, $keys) !== []) {
            $notes[] = new SourceUnsupported(UnsupportedFeature::Other, 'It talks to Upstash over its REST API ('.implode(', ', array_values(array_intersect(self::REST_KEYS, $keys))).'). Those values are kept, so it keeps using Upstash; a Redis client with REDIS_URL uses the imported Redis instead.');
        }

        return ['databases' => $databases, 'notes' => $notes];
    }

    /** The provider of a database host, or null. */
    public static function provider(?string $host): ?string
    {
        foreach (self::PROVIDERS as $suffix => $name) {
            if ($host !== null && str_ends_with($host, $suffix)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param  list<array{key: string, type: string, url: array<string, mixed>|null, raw: string|null}>  $rows
     * @param  array<string, true>  $names
     */
    private static function database(string $ref, SourceDatabaseEngine $engine, array $rows, SealedValues $values, ?DataUnlock $secretUnlock, array &$names): SourceDatabase
    {
        $urls = array_values(array_filter($rows, static fn (array $row): bool => $row['url'] !== null));
        $hostnames = [];

        foreach ($urls as $row) {
            $host = strtolower(is_string($row['url']['host'] ?? null) ? $row['url']['host'] : '');
            $hostnames[] = $host;
            $hostnames[] = self::direct($host);

            if (is_int($row['url']['port'] ?? null)) {
                $hostnames[] = $host.':'.$row['url']['port'];
            }
        }

        $provider = null;

        foreach ($hostnames as $host) {
            $provider ??= self::provider($host);
        }

        $base = $provider ?? $engine->value;
        $name = $base;

        for ($n = 2; isset($names[$name]); $n++) {
            $name = $base.'-'.$n;
        }

        $names[$name] = true;
        $notes = $provider === 'supabase'
            ? [new SourceUnsupported(UnsupportedFeature::Other, 'The data comes along, Supabase’s own services (Auth, Storage, Realtime) don’t: apps that call them keep using Supabase. To move Supabase as a whole, import the Supabase project instead.')]
            : [];

        $best = self::dumpUrl($engine, $urls);

        if ($best === null) {
            return new SourceDatabase(
                ref: $ref,
                name: $name,
                engine: $engine,
                access: new DataAccess(unlock: $engine === SourceDatabaseEngine::Postgres ? $secretUnlock : null),
                unsupported: $notes,
            );
        }

        $user = is_string($best['user'] ?? null) ? rawurldecode($best['user']) : null;
        $password = is_string($best['pass'] ?? null) ? rawurldecode($best['pass']) : null;
        $database = ltrim(is_string($best['path'] ?? null) ? rawurldecode($best['path']) : '', '/');

        return new SourceDatabase(
            ref: $ref,
            name: $name,
            engine: $engine,
            hostnames: array_values(array_unique($hostnames)),
            databases: $engine === SourceDatabaseEngine::Postgres ? [$database === '' ? 'postgres' : $database] : [],
            users: $user === null ? [] : [new SourceDatabaseUser($user, $password === null ? null : $values->seal($password))],
            access: new DataAccess(url: $values->seal(self::build($best)), public: true),
            unsupported: $notes,
        );
    }

    /**
     * The URL pg_dump connects to: an unpooled one when the platform hands
     * one out, else the pooled one turned into a direct connection.
     *
     * @param  list<array{key: string, type: string, url: array<string, mixed>|null, raw: string|null}>  $rows
     * @return array<string, mixed>|null
     */
    private static function dumpUrl(SourceDatabaseEngine $engine, array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }

        usort($rows, static fn (array $a, array $b): int => self::rank($b) <=> self::rank($a) ?: strcmp($a['key'], $b['key']));
        $url = $rows[0]['url'] ?? [];

        if ($engine === SourceDatabaseEngine::Postgres) {
            $host = strtolower(is_string($url['host'] ?? null) ? $url['host'] : '');
            $url['host'] = self::direct($host);

            if (str_ends_with($host, 'pooler.supabase.com') && ($url['port'] ?? null) === 6543) {
                $url['port'] = 5432;
            }

            $query = [];
            parse_str(is_string($url['query'] ?? null) ? $url['query'] : '', $query);
            unset($query['pgbouncer'], $query['connection_limit'], $query['pool_timeout']);
            $url['query'] = http_build_query($query);
        }

        return $url;
    }

    /**
     * @param  array{key: string, type: string, url: array<string, mixed>|null, raw: string|null}  $row
     */
    private static function rank(array $row): int
    {
        $key = strtoupper($row['key']);
        $host = is_string($row['url']['host'] ?? null) ? $row['url']['host'] : '';

        return match (true) {
            $row['type'] === 'postgres-url-non-pooling' => 4,
            str_contains($key, 'UNPOOLED') || str_contains($key, 'NON_POOLING') || str_contains($key, 'DIRECT') => 3,
            ! str_contains($host, 'pooler') => 2,
            default => 1,
        };
    }

    /** Neon's pooled host `ep-x-pooler.region.aws.neon.tech` is `ep-x.region.aws.neon.tech` without the pooler. */
    private static function direct(string $host): string
    {
        return str_ends_with($host, '.neon.tech') ? str_replace('-pooler.', '.', $host) : $host;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parse(string $value): ?array
    {
        $value = trim($value);

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) !== 1) {
            return null;
        }

        $url = parse_url($value);

        return is_array($url) && is_string($url['host'] ?? null) ? $url : null;
    }

    /**
     * @param  array<string, mixed>  $url
     */
    private static function build(array $url): string
    {
        $scheme = is_string($url['scheme'] ?? null) ? $url['scheme'] : 'postgresql';
        $user = is_string($url['user'] ?? null) ? $url['user'] : null;
        $pass = is_string($url['pass'] ?? null) ? $url['pass'] : null;
        $userinfo = $user === null ? '' : $user.($pass === null ? '' : ':'.$pass).'@';
        $port = is_int($url['port'] ?? null) ? ':'.$url['port'] : '';
        $path = is_string($url['path'] ?? null) ? $url['path'] : '/';
        $query = is_string($url['query'] ?? null) && $url['query'] !== '' ? '?'.$url['query'] : '';

        return $scheme.'://'.$userinfo.(is_string($url['host'] ?? null) ? $url['host'] : '').$port.$path.$query;
    }
}
