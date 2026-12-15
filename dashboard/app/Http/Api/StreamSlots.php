<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\Exceptions\ApiError;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Caps open server-sent event streams (docs/16 §2.3). Each stream holds one
 * PHP thread while it is open, and the same threads serve the dashboard and
 * launchroomd's /daemon/v1 calls, so the rate limit alone is no bound: a
 * client could keep many streams open with a few requests a minute.
 *
 * A slot is counted per token, per user and instance-wide (Valkey, under one
 * lock); above `api.streams.max_per_token`, `max_per_user` or `max_open` the
 * request is refused with `429 too_many_streams`. Slots are released when
 * the stream ends (also from a shutdown function, since PHP stops a script
 * whose client went away) and expire on their own a minute after a stream's
 * maximum length, so a crashed request never keeps one.
 */
final class StreamSlots
{
    private const string PREFIX = 'launchroom:api-streams:';

    /**
     * @throws ApiError when a limit is reached
     */
    public function acquire(Request $request): StreamSlot
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        $keys = [
            'open' => self::PREFIX.'all',
            'user' => self::PREFIX.'user:'.($user instanceof User ? $user->id : 'guest'),
        ];

        $tokenId = $token instanceof PersonalAccessToken ? $token->getKey() : null;

        if (is_int($tokenId) || is_string($tokenId)) {
            $keys['token'] = self::PREFIX.'token:'.$tokenId;
        }

        $limits = [
            'open' => config()->integer('api.streams.max_open'),
            'user' => config()->integer('api.streams.max_per_user'),
            'token' => config()->integer('api.streams.max_per_token'),
        ];

        $id = 's'.Str::random(20);
        $now = time();
        $expires = $now + config()->integer('api.streams.max_seconds') + 60;

        try {
            $refused = $this->locked(function (Repository $cache) use ($keys, $limits, $id, $now, $expires): ?string {
                $held = [];

                foreach ($keys as $scope => $key) {
                    $held[$scope] = $this->live($cache, $key, $now);

                    if (count($held[$scope]) >= $limits[$scope]) {
                        return $scope;
                    }
                }

                foreach ($keys as $scope => $key) {
                    $cache->put($key, [...($held[$scope] ?? []), $id => $expires], $expires - $now);
                }

                return null;
            });
        } catch (LockTimeoutException) {
            // Busy counting: refuse rather than open an uncounted stream.
            $refused = 'open';
        }

        if ($refused !== null) {
            throw new ApiError('too_many_streams', match ($refused) {
                'token' => 'This token already has the most log streams open at once. Close one and try again.',
                'user' => 'You already have the most log streams open at once. Close one and try again.',
                default => 'The dashboard has the most log streams open at once. Try again in a minute.',
            }, 429);
        }

        $slot = new StreamSlot(function () use ($keys, $id): void {
            try {
                $this->locked(function (Repository $cache) use ($keys, $id): null {
                    $now = time();

                    foreach ($keys as $key) {
                        $live = $this->live($cache, $key, $now);
                        unset($live[$id]);
                        $live === [] ? $cache->forget($key) : $cache->put($key, $live, max(1, max($live) - $now));
                    }

                    return null;
                });
            } catch (LockTimeoutException) {
                // The slot expires on its own.
            }
        });

        // Released from here too, so a request that fails after taking the
        // slot (or whose client went away, which ends the script at its next
        // write) never keeps it until it expires.
        register_shutdown_function(static function () use ($slot): void {
            try {
                $slot->release();
            } catch (Throwable) {
                // Too late to count it down: the slot expires on its own.
            }
        });

        return $slot;
    }

    /**
     * Open streams of a key: slot id → expiry, expired ones left out.
     *
     * @return array<string, int>
     */
    private function live(Repository $cache, string $key, int $now): array
    {
        $slots = $cache->get($key);

        if (! is_array($slots)) {
            return [];
        }

        $live = [];

        foreach ($slots as $id => $expires) {
            if (is_string($id) && is_int($expires) && $expires > $now) {
                $live[$id] = $expires;
            }
        }

        return $live;
    }

    /**
     * @template T
     *
     * @param  callable(Repository): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        return Cache::lock(self::PREFIX.'lock', 5)->block(3, static fn (): mixed => $callback(Cache::store()));
    }
}
