<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Vercel;

use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\DevApiHosts;
use App\Services\Imports\Readers\Support\HostedApi;
use App\Services\Imports\Readers\Support\HostedPlatform;
use App\Support\Imports\SourceConnection;

/**
 * Vercel's REST API (https://vercel.com/docs/rest-api) at its fixed
 * address with an access token. Every request names the team (`teamId`)
 * except the team list itself. Vercel limits requests per endpoint and
 * answers 429 with `X-RateLimit-Reset`; HostedApi turns that into a
 * rate-limited failure the discovery pauses on.
 */
final readonly class VercelApi
{
    public const string BASE = 'https://api.vercel.com';

    /** Vercel's page size limit for lists. */
    public const int PAGE = 100;

    public function __construct(
        private HostedApi $api,
    ) {}

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null null when Vercel answers 404
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, ?string $teamId, array $query = []): ?array
    {
        return $this->api->get(DevApiHosts::platform(ImportSourceKind::Vercel, self::platform()), $connection->token, $path, $teamId === null ? $query : ['teamId' => $teamId, ...$query]);
    }

    public static function platform(): HostedPlatform
    {
        return new HostedPlatform(
            label: 'Vercel',
            base: self::BASE,
            rejected: 'Vercel didn’t accept this token. Create one under Account Settings → Tokens with your account or the team as its scope.',
            forbidden: 'This Vercel token can’t read everything the import needs. Create it with your account or the whole team as its scope, not one project.',
        );
    }
}
