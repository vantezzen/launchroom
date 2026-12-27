<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Heroku;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Services\Imports\Readers\Support\DevApiHosts;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * Heroku's Platform API v3 (https://devcenter.heroku.com/articles/platform-api-reference):
 * the fixed host `api.heroku.com`, `Accept: application/vnd.heroku+json; version=3`,
 * a direct authorization in `Authorization: Bearer`, GET only. Lists are
 * paged with the `Range` header (206 + `Next-Range`). The account's pool
 * of 4500 requests refills about 75 a minute; a 429 stops the read with
 * a rate-limited failure, and discovery starts over later.
 */
final readonly class HerokuApi
{
    public const string BASE = 'https://api.heroku.com';

    public const string ACCEPT = 'application/vnd.heroku+json; version=3';

    public const int TIMEOUT_SECONDS = 30;

    /** Pages of one list at most (1000 rows each). */
    public const int MAX_PAGES = 10;

    public function __construct(
        private SafeHttpClient $http,
    ) {}

    public static function rejected(): string
    {
        return 'Heroku didn’t accept this token. Create one under Account Settings → Applications → Authorizations, or with heroku authorizations:create --scope read-protected.';
    }

    public static function readProtected(): MissingScope
    {
        return new MissingScope('read-protected', 'To read config vars, which hold database URLs and secrets. Create the authorization with the read-protected scope.');
    }

    /**
     * One object, or null when Heroku answers 404 (or 403 with $optional).
     *
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function object(SourceConnection $connection, string $path, bool $optional = false): ?array
    {
        $response = $this->send($connection, $path);

        if ($response->status() === 404 || ($optional && $response->status() === 403)) {
            return null;
        }

        $this->check($response, $path);
        $decoded = $this->decode($response);

        return array_is_list($decoded) && $decoded !== [] ? null : $decoded;
    }

    /**
     * Every row of a list, following `Next-Range`; [] on 404 (or 403 with $optional).
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    public function list(SourceConnection $connection, string $path, bool $optional = false, string $range = 'id ..; max=1000', int $pages = self::MAX_PAGES): array
    {
        $rows = [];

        for ($page = 0; $page < $pages; $page++) {
            $response = $this->send($connection, $path, $range);

            if ($response->status() === 404 || ($optional && $response->status() === 403)) {
                return $rows;
            }

            $this->check($response, $path);
            $decoded = $this->decode($response);

            if (! array_is_list($decoded)) {
                throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Heroku’s API answered in a shape launchroom doesn’t know.');
            }

            array_push($rows, ...array_values(array_filter($decoded, is_array(...))));
            $next = trim($response->header('Next-Range'));

            if ($response->status() !== 206 || $next === '') {
                return $rows;
            }

            $range = $next;
        }

        return $rows;
    }

    /**
     * Whether the token may read a path (403 is "no", 2xx "yes").
     *
     * @throws SourceReaderFailed
     */
    public function allowed(SourceConnection $connection, string $path): bool
    {
        $response = $this->send($connection, $path);

        if ($response->status() === 403) {
            return false;
        }

        $this->check($response, $path);

        return true;
    }

    /**
     * @throws SourceReaderFailed
     */
    private function send(SourceConnection $connection, string $path, ?string $range = null): Response
    {
        $headers = ['Authorization' => 'Bearer '.$connection->token, 'Accept' => self::ACCEPT];

        if ($range !== null) {
            $headers['Range'] = $range;
        }

        try {
            return DevApiHosts::client($this->http, ImportSourceKind::Heroku)->withTimeout(self::TIMEOUT_SECONDS)->get(DevApiHosts::base(ImportSourceKind::Heroku, self::BASE).$path, [], $headers);
        } catch (ConnectionException|UnsafeUrl) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, 'Heroku’s API didn’t answer. Try again in a moment.');
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Heroku sent an answer larger than launchroom reads.');
        }
    }

    /**
     * @throws SourceReaderFailed
     */
    private function check(Response $response, string $path): void
    {
        if ($response->successful()) {
            return;
        }

        throw match (true) {
            $response->status() === 401 => new SourceReaderFailed(SourceFailureReason::Unauthorized, self::rejected()),
            $response->status() === 429 => SourceReaderFailed::rateLimited('Heroku’s API limit for this account is used up for now. Reading continues automatically.', CarbonImmutable::now()->addSeconds(max(60, min(3600, (int) $response->header('Retry-After'))))),
            $response->status() === 403 => SourceReaderFailed::missingScopes('This token may not read everything launchroom needs.', [self::readProtected()]),
            default => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Heroku answered {$this->route($path)} with an error (HTTP {$response->status()}). Try again in a moment."),
        };
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function decode(Response $response): array
    {
        try {
            $decoded = json_decode($response->body(), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Heroku’s API answered in a shape launchroom doesn’t know.');
        }

        return is_array($decoded) ? $decoded : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Heroku’s API answered in a shape launchroom doesn’t know.');
    }

    /** The route without ids or names, for a message (`/apps/…/formation`). */
    private function route(string $path): string
    {
        return (string) preg_replace('#/(apps|pipelines|teams|addons)/[^/?]+#', '/$1/…', explode('?', $path, 2)[0]);
    }
}
