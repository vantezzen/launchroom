<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Dokploy;

use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\PanelClient;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * Dokploy's API (tRPC over REST, docs/notes/2026-12-imports/03 §1.1): every
 * read is `GET <panel>/api/<router>.<procedure>?<input>` with the key in
 * `x-api-key`. Only queries, never a mutation.
 */
final readonly class DokployApi
{
    public const string LABEL = 'Dokploy';

    /**
     * A 401 looks the same for a wrong key and for a key over Dokploy's API
     * rate limit: better-auth rejects both before the procedure runs. A key
     * created through Dokploy's API with the defaults allows 10 requests a day.
     */
    public const string REJECTED = 'Dokploy didn’t accept this API key. Create one in Dokploy under Settings → Profile → API/CLI with an owner or admin account. A key created through Dokploy’s API keeps its rate limit of 10 requests a day unless it is turned off, and then stops working after a few reads.';

    public const string STOPPED = 'Dokploy stopped accepting the API key partway through. This happens when the key has Dokploy’s API rate limit on (10 requests a day): create a key in Settings → Profile → API/CLI, where the limit is off, and connect again.';

    public function __construct(
        private PanelClient $panel,
    ) {}

    /**
     * @param  array<string, string>  $input
     *
     * @throws SourceReaderFailed
     */
    public function query(SourceConnection $connection, string $procedure, array $input = [], bool $verified = true, ?Response $response = null): mixed
    {
        $response ??= $this->send($connection, $procedure, $input);

        return match (true) {
            $response->successful() => $this->decode($response),
            $response->status() === 401 => throw new SourceReaderFailed(SourceFailureReason::Unauthorized, $verified ? self::STOPPED : self::REJECTED),
            $response->status() === 403 => throw SourceReaderFailed::missingScopes('This Dokploy key may not read everything. Use a key of the organization’s owner or an admin.', [DokployReader::ownerScope()]),
            $response->status() === 404 && ! $verified => throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'No Dokploy API answered at this address. Enter the address you open Dokploy at.'),
            $response->status() === 429 => throw SourceReaderFailed::rateLimited('Dokploy asked launchroom to slow down. Reading continues shortly.', CarbonImmutable::now()->addSeconds(max(60, min(3600, (int) $response->header('Retry-After'))))),
            default => throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Dokploy answered {$procedure} with an error (HTTP {$response->status()}). Check that it runs a current version."),
        };
    }

    /**
     * The same read, or null when this Dokploy doesn't have the procedure
     * or the key may not use it (older versions, admin-only reads).
     *
     * @param  array<string, string>  $input
     *
     * @throws SourceReaderFailed
     */
    public function optional(SourceConnection $connection, string $procedure, array $input = []): mixed
    {
        $response = $this->send($connection, $procedure, $input);

        return in_array($response->status(), [403, 404], true) ? null : $this->query($connection, $procedure, $input, response: $response);
    }

    /**
     * @param  array<string, string>  $input
     *
     * @throws SourceReaderFailed
     */
    private function send(SourceConnection $connection, string $procedure, array $input): Response
    {
        return $this->panel->get($connection, '/api/'.$procedure, $input, ['x-api-key' => $connection->token], self::LABEL);
    }

    /**
     * @throws SourceReaderFailed
     */
    private function decode(Response $response): mixed
    {
        try {
            return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Dokploy’s API. Enter the address you open Dokploy at.');
        }
    }
}
