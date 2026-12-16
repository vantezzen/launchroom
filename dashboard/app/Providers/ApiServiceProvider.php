<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Routing\TeamScopedBindings;
use App\Models\ApiToken;
use App\Models\DeployHook;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;

/**
 * Public API v1 (docs/16): team-bound tokens, fail-closed expiry, last-used
 * IP and the API's rate limits.
 */
final class ApiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(ApiToken::class);

        // Fail closed: a token without an expiry or a team is never valid
        // (docs/09 R11), whatever Sanctum's own checks say.
        Sanctum::authenticateAccessTokensUsing(static fn (mixed $token, bool $valid): bool => $valid
            && $token instanceof ApiToken
            && $token->isUsable()
            && $token->tokenable_type === (new User)->getMorphClass());

        // Sanctum saves last_used_at right after this event; the IP rides along.
        Event::listen(TokenAuthenticated::class, function (TokenAuthenticated $event): void {
            if ($event->token instanceof ApiToken) {
                $event->token->last_used_ip = $this->app->make(Request::class)->ip();
            }
        });

        // Settings → Tokens & CLI: only the signed-in user's own tokens resolve.
        TeamScopedBindings::define('apiToken', ApiToken::class, static function (Builder $query, User $user): void {
            $query->ownedBy($user);
        });

        // Settings → Tokens & CLI (For CI): robot tokens of the user's teams (docs/16 §1.4).
        TeamScopedBindings::define('robotToken', ApiToken::class, static function (Builder $query, User $user): void {
            $query->whereIn('team_id', $user->teamIdsQuery())
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', User::query()->select('id')->whereColumn('users.robot_team_id', 'personal_access_tokens.team_id'));
        });

        // Tokens & CLI → Deploy hooks (D124): hooks of the user's current teams.
        TeamScopedBindings::define('deployHook', DeployHook::class, static function (Builder $query, User $user): void {
            $query->whereIn('team_id', $user->teamIdsQuery());
        });

        $limits = static fn (string $key): int => config()->integer('api.rate_limits.'.$key);
        $byToken = static function (Request $request): string {
            $user = $request->user();
            $token = $user instanceof User ? $user->currentApiToken() : null;

            return $token instanceof ApiToken ? 'token:'.$token->id : 'ip:'.$request->ip();
        };

        RateLimiter::for('api', static fn (Request $request): Limit => Limit::perMinute($limits('requests_per_minute'))->by($byToken($request)));
        RateLimiter::for('api-write', static fn (Request $request): Limit => Limit::perMinute($limits('writes_per_minute'))->by($byToken($request)));
        RateLimiter::for('api-cli-start', static fn (Request $request): Limit => Limit::perMinute($limits('cli_starts_per_minute'))->by((string) $request->ip()));
        RateLimiter::for('oauth-register', static fn (Request $request): Limit => Limit::perMinute($limits('oauth_registrations_per_minute'))->by((string) $request->ip()));
        RateLimiter::for('oauth-token', static fn (Request $request): Limit => Limit::perMinute($limits('oauth_tokens_per_minute'))->by((string) $request->ip()));
        // A deploy hook deploys at most 6 times a minute; one address can't probe hooks quickly.
        RateLimiter::for('deploy-hooks', static fn (Request $request): array => [
            Limit::perMinute(6)->by('hook:'.(is_string($request->route('hook')) ? $request->route('hook') : '')),
            Limit::perMinute(30)->by('hook-ip:'.$request->ip()),
        ]);
        RateLimiter::for('api-cli-poll', static fn (Request $request): Limit => Limit::perMinute($limits('cli_polls_per_minute'))->by((string) $request->ip()));
    }
}
