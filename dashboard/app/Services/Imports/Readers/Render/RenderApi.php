<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Render;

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
 * Render's public REST API (https://api-docs.render.com): the fixed host
 * `api.render.com/v1`, an API key in `Authorization: Bearer` (a read-only
 * key is enough), GET only. Lists answer `[{cursor, <resource>: {…}}]`
 * and are paged by `cursor` with at most 100 rows a page. GET requests
 * are limited to 400 a minute; a 429 stops the read with a rate-limited
 * failure, and discovery starts over later.
 */
final readonly class RenderApi
{
    public const string BASE = 'https://api.render.com/v1';

    public const int TIMEOUT_SECONDS = 30;

    public const int PAGE = 100;

    /** Pages of one list at most. */
    public const int MAX_PAGES = 20;

    public function __construct(
        private SafeHttpClient $http,
    ) {}

    public static function rejected(): string
    {
        return 'Render didn’t accept this API key. Create one under Account Settings → API Keys (Read only is enough).';
    }

    /**
     * @return array<array-key, mixed>|null null on 404
     *
     * @throws SourceReaderFailed
     */
    public function object(SourceConnection $connection, string $path): ?array
    {
        $response = $this->send($connection, $path, []);

        if ($response->status() === 404) {
            return null;
        }

        $this->check($response, $path);

        return $this->decode($response);
    }

    /**
     * Every `$key` object of a cursor-paged list.
     *
     * @param  array<string, string>  $query
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    public function list(SourceConnection $connection, string $path, string $key, array $query = []): array
    {
        $rows = [];
        $query = ['limit' => (string) self::PAGE, ...$query];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->send($connection, $path, $query);

            if ($response->status() === 404) {
                return $rows;
            }

            $this->check($response, $path);
            $decoded = $this->decode($response);

            if (! array_is_list($decoded)) {
                throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Render’s API answered in a shape launchroom doesn’t know.');
            }

            $cursor = null;

            foreach ($decoded as $item) {
                if (! is_array($item)) {
                    continue;
                }

                // Most lists wrap each row (`{cursor, service: {…}}`); some answer the rows themselves.
                $row = is_array($item[$key] ?? null) ? $item[$key] : (isset($item['id']) ? $item : null);

                if ($row !== null) {
                    $rows[] = $row;
                    $cursor = is_string($item['cursor'] ?? null) ? $item['cursor'] : $cursor;
                }
            }

            if (count($decoded) < self::PAGE || $cursor === null) {
                return $rows;
            }

            $query['cursor'] = $cursor;
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $query
     *
     * @throws SourceReaderFailed
     */
    private function send(SourceConnection $connection, string $path, array $query): Response
    {
        try {
            return DevApiHosts::client($this->http, ImportSourceKind::Render)->withTimeout(self::TIMEOUT_SECONDS)->get(DevApiHosts::base(ImportSourceKind::Render, self::BASE).$path, $query, ['Authorization' => 'Bearer '.$connection->token, 'Accept' => 'application/json']);
        } catch (ConnectionException|UnsafeUrl) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, 'Render’s API didn’t answer. Try again in a moment.');
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Render sent an answer larger than launchroom reads.');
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
            $response->status() === 403 => new SourceReaderFailed(SourceFailureReason::MissingScope, 'This API key may not read everything launchroom needs. Create a key for the whole workspace.'),
            $response->status() === 429 => SourceReaderFailed::rateLimited('Render asked launchroom to slow down. Reading continues automatically.', CarbonImmutable::now()->addSeconds(max(60, min(3600, (int) $response->header('Retry-After'))))),
            default => new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Render answered {$this->route($path)} with an error (HTTP {$response->status()}). Try again in a moment."),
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
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Render’s API answered in a shape launchroom doesn’t know.');
        }

        return is_array($decoded) ? $decoded : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Render’s API answered in a shape launchroom doesn’t know.');
    }

    /** The route without ids, for a message (`/services/…/env-vars`). */
    private function route(string $path): string
    {
        return (string) preg_replace('#/(services|postgres|key-value|env-groups|owners|projects)/[^/?]+#', '/$1/…', $path);
    }
}
