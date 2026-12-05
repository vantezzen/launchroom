<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Coolify;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\PanelClient;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * Coolify v4's REST API (`<panel>/api/v1`, research 03 §2.1) with a Sanctum
 * token in `Authorization: Bearer`. Only GET routes. Its 403 answers say
 * why in `message`, which maps to a typed failure; the message itself is
 * never shown.
 */
final readonly class CoolifyApi
{
    public const string LABEL = 'Coolify';

    public function __construct(
        private PanelClient $panel,
    ) {}

    public static function readSensitive(): MissingScope
    {
        return new MissingScope('read:sensitive', 'To read variable values, database passwords and the Compose files. Create the token with read and read:sensitive.');
    }

    public static function ownerOrAdmin(): MissingScope
    {
        return new MissingScope('owner or admin', 'Coolify gives a member’s token no sensitive values. Create the token with the account of a team owner or admin.');
    }

    /**
     * @throws SourceReaderFailed
     */
    public function get(SourceConnection $connection, string $path, ?Response $response = null): mixed
    {
        $response ??= $this->send($connection, $path);

        if (! $response->successful()) {
            $this->fail($response, $path);
        }

        try {
            return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Coolify’s API. Enter the address you open Coolify at.');
        }
    }

    /**
     * The same read, or null when this Coolify doesn't have the route.
     *
     * @throws SourceReaderFailed
     */
    public function optional(SourceConnection $connection, string $path): mixed
    {
        $response = $this->send($connection, $path);

        return $response->status() === 404 ? null : $this->get($connection, $path, $response);
    }

    /**
     * Coolify's version (`/version` answers plain text, `4.7.10`).
     *
     * @throws SourceReaderFailed
     */
    public function version(SourceConnection $connection): string
    {
        $response = $this->send($connection, '/version');

        if (! $response->successful()) {
            $this->fail($response, '/version', verifying: true);
        }

        $version = trim($response->body(), " \n\r\t\"");

        if (preg_match('/^v?(\d+)\.\d+/', $version, $m) !== 1) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Coolify’s API. Enter the address you open Coolify at.');
        }

        if ($m[1] !== '4') {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "launchroom reads Coolify v4; this instance runs {$version}.");
        }

        return ltrim($version, 'v');
    }

    /**
     * @throws SourceReaderFailed
     */
    private function send(SourceConnection $connection, string $path): Response
    {
        return $this->panel->get($connection, '/api/v1'.$path, [], ['Authorization' => 'Bearer '.$connection->token], self::LABEL);
    }

    /**
     * @throws SourceReaderFailed
     */
    private function fail(Response $response, string $path, bool $verifying = false): never
    {
        $json = $response->json();
        $message = strtolower(is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : '');

        throw match (true) {
            $response->status() === 401 => new SourceReaderFailed(SourceFailureReason::Unauthorized, 'Coolify didn’t accept this API token. Check that you copied all of it, including the part before the |.'),
            $response->status() === 403 && str_contains($message, 'api is disabled') => new SourceReaderFailed(SourceFailureReason::ApiDisabled, 'Coolify’s API is turned off. Turn it on in Coolify under Settings → Advanced → API Access, then connect again.'),
            $response->status() === 403 && str_contains($message, 'not allowed to access the api') => new SourceReaderFailed(SourceFailureReason::ApiDisabled, 'Coolify only lets listed addresses use its API. Add launchroom’s address under Settings → Advanced → Allowed IPs, or leave the list empty.'),
            $response->status() === 403 && str_contains($message, 'exceed your current role') => SourceReaderFailed::missingScopes('This token was made by a team member.', [self::ownerOrAdmin()]),
            $response->status() === 403 && str_contains($message, 'missing required permissions') => SourceReaderFailed::missingScopes('This token lacks the read permission.', [new MissingScope('read', 'To read projects, applications and databases.'), self::readSensitive()]),
            $response->status() === 404 && $verifying => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'No Coolify API answered at this address. Enter the address you open Coolify at.'),
            $response->status() === 429 => SourceReaderFailed::rateLimited('Coolify asked launchroom to slow down. Reading continues shortly.', CarbonImmutable::now()->addSeconds(max(30, min(3600, (int) $response->header('Retry-After'))))),
            default => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Coolify answered {$path} with an error (HTTP {$response->status()})."),
        };
    }
}
