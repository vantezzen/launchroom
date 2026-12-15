<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a session out once its account's credentials changed elsewhere
 * (docs/09 R10). Each session remembers the account's `session_epoch` it
 * was signed in under; a password change or reset, a two-factor or passkey
 * change, a confirmed e-mail change and `./launchroom reset-password` move
 * the epoch on (User::endOtherSessions), and every older session is signed
 * out on its next request. The session that made the change stores the new
 * epoch after its request and keeps going.
 *
 * It also notes when a session signed in with a credential (not through a
 * "remember me" cookie), for the few things that need a recent sign-in
 * (ProtectTwoFactorSecrets).
 */
final readonly class EnsureSessionIsCurrent
{
    public const string EPOCH = 'auth.session_epoch';

    public const string SIGNED_IN_AT = 'auth.signed_in_at';

    public function __construct(
        private AuthFactory $auth,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $guard = $this->auth->guard('web');
        $before = $guard->user();

        if ($before instanceof User && $this->isStale($request, $guard, $before)) {
            if ($guard instanceof StatefulGuard && method_exists($guard, 'logoutCurrentDevice')) {
                $guard->logoutCurrentDevice();
            }

            $request->session()->flush();

            throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
        }

        $response = $next($request);

        $after = $guard->user();

        if ($after instanceof User) {
            if (! $before instanceof User || $before->id !== $after->id) {
                $request->session()->put(self::SIGNED_IN_AT, now()->getTimestamp());
            }

            $request->session()->put(self::EPOCH, $this->stamp($after));
        }

        return $response;
    }

    /**
     * Stored as "<user id>:<epoch>". A session without a stamp for this
     * user (one that signed in before stamps existed) is only let through,
     * and stamped, while the account's credentials never changed since;
     * otherwise it could pick up the new epoch after the change it should
     * have been signed out by. A "remember me" sign-in has just proved the
     * current remember token (rotated with every change), so it is current.
     */
    private function isStale(Request $request, Guard $guard, User $user): bool
    {
        $stored = $request->session()->get(self::EPOCH);

        if (is_string($stored) && str_starts_with($stored, $user->id.':')) {
            return $stored !== $this->stamp($user);
        }

        $viaRemember = method_exists($guard, 'viaRemember') && $guard->viaRemember() === true;

        return $user->session_epoch > 0 && ! $viaRemember;
    }

    private function stamp(User $user): string
    {
        return $user->id.':'.$user->session_epoch;
    }

    /**
     * Whether this session signed in with a credential within $seconds.
     */
    public static function signedInWithin(Request $request, int $seconds): bool
    {
        $at = $request->hasSession() ? $request->session()->get(self::SIGNED_IN_AT) : null;

        return is_int($at) && $at >= now()->getTimestamp() - $seconds;
    }
}
