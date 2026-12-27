<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Support;

use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Http\Exceptions\ResponseTooLarge;
use App\Services\Http\Exceptions\UnsafeUrl;
use App\Services\Http\SafeHttpClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use JsonException;
use SensitiveParameter;

/**
 * GET requests to a hosted platform's REST API at a fixed address (Vercel,
 * Netlify; docs/25 §2.3) with `Authorization: Bearer`, through
 * SafeHttpClient. Answers are decoded JSON; a 404 is null (the thing isn't
 * there). Failures become SourceReaderFailed with the platform's sentence,
 * never the response body: 401 the token isn't accepted, 403 it can't see
 * that, 429 the platform's limit with when to continue (`Retry-After`,
 * else `X-RateLimit-Reset` as a Unix time).
 */
final readonly class HostedApi
{
    public const int TIMEOUT_SECONDS = 30;

    /** The longest a rate limit pauses a reading before it tries again. */
    public const int MAX_WAIT_SECONDS = 3600;

    public function __construct(
        private SafeHttpClient $http,
    ) {}

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function get(HostedPlatform $platform, #[SensitiveParameter] string $token, string $path, array $query = []): ?array
    {
        try {
            $response = ($platform->privateNetwork ? $this->http->withPrivateNetwork() : $this->http)->withTimeout(self::TIMEOUT_SECONDS)->get(
                $platform->base.$path,
                array_map(strval(...), $query),
                ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            );
        } catch (ConnectionException|UnsafeUrl) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, "{$platform->label}’s API didn’t answer. Try again in a moment.");
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$platform->label} sent an answer larger than launchroom reads.");
        }

        return $this->answer($platform, $response);
    }

    /**
     * A documented POST that reads (Supabase's read-only SQL) or hands out a
     * short-lived credential (Supabase's temporary database login); never
     * one that changes the source's setup.
     *
     * @param  array<string, mixed>  $json
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    public function post(HostedPlatform $platform, #[SensitiveParameter] string $token, string $path, array $json): ?array
    {
        try {
            $response = ($platform->privateNetwork ? $this->http->withPrivateNetwork() : $this->http)->withTimeout(self::TIMEOUT_SECONDS)->postJson(
                $platform->base.$path,
                $json,
                ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            );
        } catch (ConnectionException|UnsafeUrl) {
            throw new SourceReaderFailed(SourceFailureReason::Unreachable, "{$platform->label}’s API didn’t answer. Try again in a moment.");
        } catch (ResponseTooLarge) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$platform->label} sent an answer larger than launchroom reads.");
        }

        return $this->answer($platform, $response);
    }

    /**
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    private function answer(HostedPlatform $platform, Response $response): ?array
    {
        return match (true) {
            $response->status() === 429 => throw SourceReaderFailed::rateLimited("{$platform->label}’s API limit for this token is used up for now. Reading continues automatically.", $this->retryAt($response)),
            $response->status() === 401 => throw new SourceReaderFailed(SourceFailureReason::Unauthorized, $platform->rejected),
            $response->status() === 403 => throw new SourceReaderFailed(SourceFailureReason::MissingScope, $platform->forbidden),
            $response->status() === 404 => null,
            ! $response->successful() => throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$platform->label}’s API answered with an error (HTTP {$response->status()}). Try again in a moment."),
            default => $this->decode($platform, $response),
        };
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function decode(HostedPlatform $platform, Response $response): array
    {
        try {
            $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }

        return is_array($body) ? $body : throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, "{$platform->label}’s API answered in a shape launchroom doesn’t know.");
    }

    private function retryAt(Response $response): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $retryAfter = $response->header('Retry-After');
        $reset = $response->header('X-RateLimit-Reset');

        $at = match (true) {
            ctype_digit($retryAfter) => $now->addSeconds((int) $retryAfter),
            ctype_digit($reset) && (int) $reset > 1_000_000_000 => CarbonImmutable::createFromTimestamp((int) $reset),
            ctype_digit($reset) => $now->addSeconds((int) $reset),
            default => $now->addMinute(),
        };

        return match (true) {
            $at->lessThan($now) => $now->addSecond(),
            $at->greaterThan($now->addSeconds(self::MAX_WAIT_SECONDS)) => $now->addSeconds(self::MAX_WAIT_SECONDS),
            default => $at,
        };
    }
}
