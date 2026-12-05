<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * Keeps launchroom inside Railway's API limits per token (docs/25 §2.2):
 * a request budget per hour, shared by every run reading with the same
 * token, sized by the `X-RateLimit-Limit` Railway sent last (100 an hour on
 * the free plan until it said otherwise), and a hard stop until the window
 * resets once Railway reports nothing left or answers 429.
 *
 * Keys are a hash of the token, never the token.
 */
final readonly class RailwayRateLimiter
{
    /** Railway's free plan: 100 requests an hour (https://docs.railway.com/integrations/api). */
    public const int DEFAULT_LIMIT = 100;

    public const int WINDOW_SECONDS = 3600;

    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
    ) {}

    /**
     * Takes one request from the budget, or says when the next one is allowed.
     */
    public function reserve(#[SensitiveParameter] string $token): ?CarbonImmutable
    {
        $key = $this->key($token);
        $blocked = $this->cache->get($key.':blocked');

        if (is_int($blocked) && $blocked > CarbonImmutable::now()->getTimestamp()) {
            return CarbonImmutable::createFromTimestamp($blocked);
        }

        $limit = $this->cache->get($key.':limit');
        $limit = is_int($limit) && $limit > 0 ? $limit : self::DEFAULT_LIMIT;

        if ($this->limiter->tooManyAttempts($key, $limit)) {
            return CarbonImmutable::now()->addSeconds(max(1, $this->limiter->availableIn($key)));
        }

        $this->limiter->hit($key, self::WINDOW_SECONDS);

        return null;
    }

    /**
     * Learns the plan's limit from an answer and stops early when Railway
     * says the window is used up. Returns when requests are allowed again
     * if the answer was a 429.
     */
    public function observe(#[SensitiveParameter] string $token, Response $response): ?CarbonImmutable
    {
        $key = $this->key($token);
        $limit = $response->header('X-RateLimit-Limit');

        if (ctype_digit($limit) && (int) $limit > 0) {
            $this->cache->put($key.':limit', (int) $limit, self::WINDOW_SECONDS * 24);
        }

        $reset = $this->reset($response);

        if ($response->status() === 429) {
            $until = $reset ?? CarbonImmutable::now()->addSeconds(self::WINDOW_SECONDS / 4);
            $this->block($key, $until);

            return $until;
        }

        if ($response->header('X-RateLimit-Remaining') === '0') {
            $this->block($key, $reset ?? CarbonImmutable::now()->addSeconds(self::WINDOW_SECONDS / 4));
        }

        return null;
    }

    private function block(string $key, CarbonImmutable $until): void
    {
        $this->cache->put($key.':blocked', $until->getTimestamp(), max(1, $until->getTimestamp() - CarbonImmutable::now()->getTimestamp()));
    }

    /**
     * `Retry-After` in seconds, else `X-RateLimit-Reset` as a Unix time,
     * seconds from now or a date; capped at one window.
     */
    private function reset(Response $response): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $retryAfter = $response->header('Retry-After');
        $reset = $response->header('X-RateLimit-Reset');

        $at = match (true) {
            ctype_digit($retryAfter) => $now->addSeconds((int) $retryAfter),
            ctype_digit($reset) && (int) $reset > 1_000_000_000 => CarbonImmutable::createFromTimestamp((int) $reset),
            ctype_digit($reset) => $now->addSeconds((int) $reset),
            $reset !== '' && strtotime($reset) !== false => CarbonImmutable::createFromTimestamp((int) strtotime($reset)),
            default => null,
        };

        return $at === null ? null : ($at->greaterThan($now->addSeconds(self::WINDOW_SECONDS)) ? $now->addSeconds(self::WINDOW_SECONDS) : ($at->lessThan($now) ? $now->addSecond() : $at));
    }

    private function key(#[SensitiveParameter] string $token): string
    {
        return 'imports:railway:'.substr(hash('sha256', $token), 0, 40);
    }
}
