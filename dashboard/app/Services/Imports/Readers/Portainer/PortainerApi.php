<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Portainer;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\PanelClient;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * Portainer's API (https://docs.portainer.io/api/access, research 03 §4):
 * GET `<panel>/api/…` with an access token in `X-API-Key`. Docker state
 * comes through Portainer's Docker proxy
 * (`/api/endpoints/{id}/docker/…`), and launchroom only lists and
 * inspects there: containers, images. Never a change.
 */
final readonly class PortainerApi
{
    public const string LABEL = 'Portainer';

    public function __construct(
        private PanelClient $panel,
    ) {}

    public static function administrator(): MissingScope
    {
        return new MissingScope('administrator', 'A standard user’s token only sees the environments and stacks shared with that user, so the import would miss the rest. Create the token with an administrator’s account.');
    }

    /**
     * The decoded answer, or null when Portainer doesn't have it
     * (`$optional`: 404, and 409 for a git stack whose file changed).
     *
     * @param  array<string, string>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, array $query = [], bool $optional = false, bool $verified = true): ?array
    {
        $response = $this->panel->get($connection, '/api'.$path, $query, ['X-API-Key' => $connection->token], self::LABEL);

        if ($optional && in_array($response->status(), [404, 409], true)) {
            return null;
        }

        if (! $response->successful()) {
            throw match ($response->status()) {
                401 => new SourceReaderFailed(SourceFailureReason::Unauthorized, $verified
                    ? 'Portainer stopped accepting the access token partway through. Create a new one under My account, Access tokens, and reconnect.'
                    : 'Portainer didn’t accept this access token. Create one under My account, Access tokens (an administrator account).'),
                403 => SourceReaderFailed::missingScopes('This Portainer access token may not read everything. Use a token of an administrator.', [self::administrator()]),
                404 => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'No Portainer API answered at this address. Enter the address you open Portainer at.'),
                429 => SourceReaderFailed::rateLimited('Portainer asked launchroom to slow down. Reading continues shortly.', CarbonImmutable::now()->addMinute()),
                default => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Portainer answered with an error (HTTP {$response->status()}). Check that it runs a current version."),
            };
        }

        try {
            $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }

        return is_array($body) ? $body : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Portainer’s API. Enter the address you open Portainer at.');
    }
}
