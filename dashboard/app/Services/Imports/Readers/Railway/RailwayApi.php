<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use JsonException;

/**
 * Railway's public GraphQL API (https://docs.railway.com/integrations/api):
 * one fixed endpoint, an account or workspace token in `Authorization:
 * Bearer`, queries only. Every request first takes one from the token's
 * budget (RailwayRateLimiter); when there is none left, or Railway answers
 * 429, the read stops with a rate-limited failure carrying when to resume.
 *
 * GraphQL reports failures as HTTP 200 with `errors`; callers get the
 * `data` and the error codes, never Railway's messages.
 */
final readonly class RailwayApi
{
    public const string ENDPOINT = 'https://backboard.railway.com/graphql/v2';

    public const int TIMEOUT_SECONDS = 30;

    public function __construct(
        private SafeHttpClient $http,
        private RailwayRateLimiter $limiter,
    ) {}

    /**
     * @param  array<string, mixed>  $variables
     * @return array{data: array<string, mixed>, errors: list<array{path: string, code: string, unauthorized: bool}>}
     *
     * @throws SourceReaderFailed
     */
    public function query(SourceConnection $connection, string $operation, string $document, array $variables = []): array
    {
        $wait = $this->limiter->reserve($connection->token);

        if ($wait instanceof CarbonImmutable) {
            throw SourceReaderFailed::rateLimited('Railway’s API limit for this token is used up for now. Reading continues automatically.', $wait);
        }

        try {
            $response = $this->http->withTimeout(self::TIMEOUT_SECONDS)->postJson(
                self::ENDPOINT,
                ['operationName' => $operation, 'query' => $document, 'variables' => (object) $variables],
                ['Authorization' => 'Bearer '.$connection->token, 'Accept' => 'application/json'],
            );
        } catch (ConnectionException|UnsafeUrl) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, 'Railway’s API didn’t answer. Try again in a moment.');
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Railway sent an answer larger than launchroom reads.');
        }

        $retryAt = $this->limiter->observe($connection->token, $response);

        if ($retryAt instanceof CarbonImmutable) {
            throw SourceReaderFailed::rateLimited('Railway’s API limit for this token is used up for now. Reading continues automatically.', $retryAt);
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new SourceReaderFailed(SourceFailureReason::Unauthorized, self::rejected());
        }

        if (! $response->successful()) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "Railway’s API answered with an error (HTTP {$response->status()}). Try again in a moment.");
        }

        try {
            $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Railway’s API answered in a shape launchroom doesn’t know.');
        }

        if (! is_array($body)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Railway’s API answered in a shape launchroom doesn’t know.');
        }

        $errors = [];

        foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $error) {
            $message = strtolower(is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '');
            $code = is_array($error) && is_array($error['extensions'] ?? null) && is_string($error['extensions']['code'] ?? null) ? $error['extensions']['code'] : '';

            if (str_contains($message, 'rate limit')) {
                throw SourceReaderFailed::rateLimited('Railway’s API limit for this token is used up for now. Reading continues automatically.', CarbonImmutable::now()->addSeconds(RailwayRateLimiter::WINDOW_SECONDS / 4));
            }

            $path = is_array($error) && is_array($error['path'] ?? null) ? implode('.', array_map(static fn (mixed $part): string => is_scalar($part) ? (string) $part : '', $error['path'])) : '';
            $errors[] = [
                'path' => $path,
                'code' => $code,
                'unauthorized' => $code === 'UNAUTHENTICATED' || $code === 'FORBIDDEN' || str_contains($message, 'not authorized') || str_contains($message, 'unauthorized'),
            ];
        }

        $data = $body['data'] ?? null;

        if (! is_array($data)) {
            throw new SourceReaderFailed(...(array_any($errors, static fn (array $error): bool => $error['unauthorized'])
                ? [SourceFailureReason::Unauthorized, self::rejected()]
                : [SourceFailureReason::UnexpectedResponse, 'Railway’s API refused a read launchroom needs. Try again in a moment.']));
        }

        /** @var array<string, mixed> $data */
        return ['data' => $data, 'errors' => $errors];
    }

    public static function rejected(): string
    {
        return 'Railway didn’t accept this token. Create an account or workspace token under Account Settings → Tokens; a project token doesn’t work for imports.';
    }
}
