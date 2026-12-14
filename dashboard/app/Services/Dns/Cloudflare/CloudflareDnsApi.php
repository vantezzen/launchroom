<?php

declare(strict_types=1);

namespace App\Services\Dns\Cloudflare;

use App\Data\Dns\DnsProviderRecordData;
use App\Data\Dns\DnsZoneData;
use App\Exceptions\DnsProviderFailed;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\Hostname;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * Cloudflare's DNS API for Set up DNS (D156, docs/05 §5.1). Only the fixed
 * API host is called, through SafeHttpClient (docs/09 R5); zone ids are
 * checked by grammar before they go into a path and names come from
 * validated hostnames. The token goes in the Authorization header only and
 * never into a message, a log line or an exception.
 */
final readonly class CloudflareDnsApi
{
    public const string API = 'https://api.cloudflare.com/client/v4';

    /** 32 lowercase hex characters: Cloudflare zone and record ids. */
    public const string ID = '/^[a-f0-9]{32}$/D';

    /**
     * Cloudflare's create-token page with the permissions filled in (token
     * template URLs, developers.cloudflare.com/fundamentals/api/how-to/
     * account-owned-token-template): Zone → Zone → Read to find the zone,
     * Zone → DNS → Edit, the only write. A template can't pick one zone, so
     * the steps say to choose the zone under Zone Resources.
     */
    public static function tokenUrl(): string
    {
        return 'https://dash.cloudflare.com/profile/api-tokens?'.http_build_query([
            'permissionGroupKeys' => json_encode([['key' => 'zone', 'type' => 'read'], ['key' => 'dns', 'type' => 'edit']], JSON_THROW_ON_ERROR),
            'accountId' => '*',
            'zoneId' => 'all',
            'name' => 'launchroom DNS',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** At most 500 zones are listed (10 pages of 50). */
    private const int ZONE_PAGES = 10;

    public function __construct(
        private SafeHttpClient $http,
    ) {}

    /**
     * Checks the token and lists the zones it can see. Read-only.
     *
     * @return list<DnsZoneData>
     *
     * @throws DnsProviderFailed
     */
    public function zones(#[SensitiveParameter] string $token): array
    {
        $verify = $this->call('GET', '/user/tokens/verify', $token);

        if ($verify->status() === 401 || $verify->status() === 403 || $verify->json('result.status') !== 'active') {
            throw DnsProviderFailed::because('Cloudflare rejected the token. Create a new one with the link above and paste it.');
        }

        $zones = [];

        for ($page = 1; $page <= self::ZONE_PAGES; $page++) {
            $response = $this->call('GET', '/zones', $token, query: ['per_page' => 50, 'page' => $page]);

            if (! $response->successful()) {
                throw DnsProviderFailed::because('The token can’t list zones (HTTP '.$response->status().'). Give it Zone → Zone → Read.');
            }

            foreach ((array) $response->json('result') as $zone) {
                $id = is_array($zone) ? ($zone['id'] ?? null) : null;
                $name = is_array($zone) && is_string($zone['name'] ?? null) ? Hostname::normalize($zone['name']) : null;

                if (is_string($id) && preg_match(self::ID, $id) === 1 && $name !== null && Hostname::isValid($name)) {
                    $zones[$id] = new DnsZoneData($id, $name, ($zone['status'] ?? 'active') === 'active');
                }
            }

            $pages = $response->json('result_info.total_pages');

            if (! is_int($pages) || $page >= $pages) {
                break;
            }
        }

        usort($zones, static fn (DnsZoneData $a, DnsZoneData $b): int => strcmp($a->name, $b->name));

        return $zones;
    }

    /**
     * Every record of one name, of any type.
     *
     * @return list<DnsProviderRecordData>
     *
     * @throws DnsProviderFailed
     */
    public function records(#[SensitiveParameter] string $token, string $zoneId, string $name): array
    {
        return $this->list($token, $zoneId, ['name' => Hostname::normalize($name)]);
    }

    /**
     * The zone's records of one type (MX and SRV, to see which names mail
     * and other services use).
     *
     * @return list<DnsProviderRecordData>
     *
     * @throws DnsProviderFailed
     */
    public function recordsOfType(#[SensitiveParameter] string $token, string $zoneId, string $type): array
    {
        return $this->list($token, $zoneId, ['type' => $type]);
    }

    /**
     * Applies deletes, patches and new records in one batch: Cloudflare runs
     * them in that order in one transaction and changes nothing when one
     * fails.
     *
     * @param  list<string>  $deletes  record ids
     * @param  list<array{id: string, type: string, name: string, content: string, proxied: bool, comment: string}>  $patches
     * @param  list<array{type: string, name: string, content: string, proxied: bool, comment: string}>  $posts
     *
     * @throws DnsProviderFailed
     */
    public function batch(#[SensitiveParameter] string $token, string $zoneId, array $deletes, array $patches, array $posts): void
    {
        $this->zoneId($zoneId);

        foreach ($deletes as $id) {
            if (preg_match(self::ID, $id) !== 1) {
                throw DnsProviderFailed::because('Cloudflare answered with an unexpected record id.');
            }
        }

        $ttl = static fn (array $record): array => [...$record, 'ttl' => 1];
        $response = $this->call('POST', '/zones/'.$zoneId.'/dns_records/batch', $token, [
            'deletes' => array_map(static fn (string $id): array => ['id' => $id], $deletes),
            'patches' => array_map($ttl, $patches),
            'posts' => array_map($ttl, $posts),
        ]);

        if (! $response->successful() || $response->json('success') !== true) {
            throw DnsProviderFailed::because($this->error($response, 'Cloudflare didn’t change the records'));
        }
    }

    /**
     * @param  array<string, string>  $filter
     * @return list<DnsProviderRecordData>
     *
     * @throws DnsProviderFailed
     */
    private function list(#[SensitiveParameter] string $token, string $zoneId, array $filter): array
    {
        $this->zoneId($zoneId);
        $response = $this->call('GET', '/zones/'.$zoneId.'/dns_records', $token, query: [...$filter, 'per_page' => 100]);

        if (! $response->successful()) {
            throw DnsProviderFailed::because($this->error($response, 'The token can’t read the zone’s records'));
        }

        $records = [];

        foreach ((array) $response->json('result') as $record) {
            if (! is_array($record) || ! is_string($record['id'] ?? null) || preg_match(self::ID, $record['id']) !== 1
                || ! is_string($record['type'] ?? null) || ! is_string($record['name'] ?? null) || ! is_string($record['content'] ?? null)) {
                continue;
            }

            $meta = is_array($record['meta'] ?? null) ? $record['meta'] : [];
            $records[] = new DnsProviderRecordData(
                id: $record['id'],
                type: strtoupper($record['type']),
                name: Hostname::normalize($record['name']),
                content: $record['content'],
                proxied: ($record['proxied'] ?? false) === true,
                locked: ($record['locked'] ?? false) === true || ($meta['read_only'] ?? false) === true,
                comment: is_string($record['comment'] ?? null) ? $record['comment'] : null,
            );
        }

        return $records;
    }

    /**
     * @param  array<array-key, mixed>|null  $json
     * @param  array<string, string|int>  $query
     *
     * @throws DnsProviderFailed
     */
    private function call(string $method, string $path, #[SensitiveParameter] string $token, ?array $json = null, array $query = []): Response
    {
        try {
            return $this->send($method === 'POST' ? 'POST' : 'GET', self::API.$path, $token, $json, $query);
        } catch (ConnectionException|UnsafeUrl) {
            throw DnsProviderFailed::because('Cloudflare could not be reached. Try again in a moment.');
        } catch (ResponseTooLarge) {
            throw DnsProviderFailed::because('Cloudflare’s API answered unexpectedly.');
        }
    }

    /**
     * The request itself. SafeHttpClient rethrows transport failures
     * (ConnectionException) as they come, next to its own exceptions.
     *
     * @param  'GET'|'POST'  $method
     * @param  array<array-key, mixed>|null  $json
     * @param  array<string, string|int>  $query
     */
    private function send(string $method, string $url, #[SensitiveParameter] string $token, ?array $json, array $query): Response
    {
        return $this->http->request($method, $url, $json, [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ], $query);
    }

    /**
     * @throws DnsProviderFailed
     */
    private function zoneId(string $zoneId): void
    {
        if (preg_match(self::ID, $zoneId) !== 1) {
            throw DnsProviderFailed::because('The zone id isn’t one Cloudflare gives out. Verify the connection again.');
        }
    }

    /** "<prefix>: <Cloudflare's first error message>" (HTTP status when there is none). */
    private function error(Response $response, string $prefix): string
    {
        if ($response->status() === 401 || $response->status() === 403) {
            return $prefix.': the token may not do this. It needs Zone → DNS → Edit for this zone.';
        }

        $message = $response->json('errors.0.message');

        return $prefix.': '.(is_string($message) && $message !== '' ? mb_strimwidth($message, 0, 200, '…') : 'HTTP '.$response->status()).'.';
    }
}
