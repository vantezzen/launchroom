<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Supabase;

use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\DevApiHosts;
use App\Services\Imports\Readers\Support\HostedApi;
use App\Services\Imports\Readers\Support\HostedPlatform;
use App\Support\Imports\SourceConnection;

/**
 * Supabase's Management API (docs/25 §2.4): `https://api.supabase.com`,
 * a personal access token as bearer. Reads are GETs; two documented POSTs
 * read too: the read-only SQL endpoint (sizes and counts) and the
 * temporary login role (`/cli/login-role`, what `supabase db dump` uses),
 * a read-only database login that expires on its own.
 */
final readonly class SupabaseApi
{
    public const string BASE = 'https://api.supabase.com';

    public function __construct(
        private HostedApi $api,
    ) {}

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null null when Supabase answers 404
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, array $query = []): ?array
    {
        return $this->api->get($this->hosted(), $connection->token, $path, $query);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function post(SourceConnection $connection, string $path, array $json): ?array
    {
        return $this->api->post($this->hosted(), $connection->token, $path, $json);
    }

    public static function platform(): HostedPlatform
    {
        return new HostedPlatform(
            label: 'Supabase',
            base: self::BASE,
            rejected: 'Supabase didn’t accept this token. Create one under Account → Access Tokens.',
            forbidden: 'This Supabase token can’t read everything the import needs. Give it the access listed on the connect step.',
        );
    }

    private function hosted(): HostedPlatform
    {
        return DevApiHosts::platform(ImportSourceKind::Supabase, self::platform());
    }
}
