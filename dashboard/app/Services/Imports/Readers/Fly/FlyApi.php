<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Fly;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\DevApiHosts;
use App\Services\Imports\Readers\Support\HostedApi;
use App\Services\Imports\Readers\Support\HostedPlatform;
use App\Support\Imports\SourceConnection;

/**
 * Fly.io's Machines API (https://docs.fly.io/machines/api/) at its fixed
 * public address, GET only. A read-only organization token
 * (`fly tokens create readonly`) starts with its scheme (`FlyV1 fm2_…`);
 * Fly accepts it whole after `Bearer`. Fly limits requests to about one a
 * second per action (burst 3) and answers 429; HostedApi turns that into
 * a rate-limited failure the discovery pauses on. Fly's GraphQL API isn't
 * documented for public use, so launchroom doesn't call it.
 */
final readonly class FlyApi
{
    public const string BASE = 'https://api.machines.dev';

    public function __construct(
        private HostedApi $api,
    ) {}

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null null when Fly answers 404
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, array $query = []): ?array
    {
        return $this->api->get(DevApiHosts::platform(ImportSourceKind::Fly, self::platform()), trim($connection->token), $path, $query);
    }

    /**
     * The same read, or null when the token may not read it (403): a
     * missing part is a warning, never a stop.
     *
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function optional(SourceConnection $connection, string $path, array $query = []): ?array
    {
        try {
            return $this->get($connection, $path, $query);
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::MissingScope) {
                return null;
            }

            throw $e;
        }
    }

    public static function platform(): HostedPlatform
    {
        return new HostedPlatform(
            label: 'Fly.io',
            base: self::BASE,
            rejected: self::rejected(),
            forbidden: 'This Fly.io token can’t read the organization’s apps. Create a read-only token for the organization with fly tokens create readonly.',
        );
    }

    public static function rejected(): string
    {
        return 'Fly.io didn’t accept this token. Create one with fly tokens create readonly and paste it with its FlyV1 prefix.';
    }

    public static function organization(): MissingScope
    {
        return new MissingScope('organization', 'Enter the slug of the organization the token was created for (fly orgs list shows it), or create the token for this organization.');
    }
}
