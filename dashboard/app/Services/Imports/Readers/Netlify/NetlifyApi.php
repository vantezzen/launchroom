<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Netlify;

use App\Enums\Imports\ImportSourceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\DevApiHosts;
use App\Services\Imports\Readers\Support\HostedApi;
use App\Services\Imports\Readers\Support\HostedPlatform;
use App\Support\Imports\SourceConnection;

/**
 * Netlify's REST API (https://open-api.netlify.com) at its fixed address
 * with a personal access token (full access to every team of its user;
 * Netlify has no read-only tokens). Netlify allows 500 requests a minute
 * and answers 429 beyond; HostedApi turns that into a rate-limited failure
 * the discovery pauses on.
 */
final readonly class NetlifyApi
{
    public const string BASE = 'https://api.netlify.com/api/v1';

    /** Netlify's page size limit for lists. */
    public const int PAGE = 100;

    public function __construct(
        private HostedApi $api,
    ) {}

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null null when Netlify answers 404
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, array $query = []): ?array
    {
        return $this->api->get(DevApiHosts::platform(ImportSourceKind::Netlify, self::platform()), $connection->token, $path, $query);
    }

    public static function platform(): HostedPlatform
    {
        return new HostedPlatform(
            label: 'Netlify',
            base: self::BASE,
            rejected: 'Netlify didn’t accept this token. Create a personal access token under User settings → Applications.',
            forbidden: 'This Netlify token can’t read everything the import needs. Create it with a user who is an owner of the team; for a SAML team, allow access to it when you create the token.',
        );
    }
}
