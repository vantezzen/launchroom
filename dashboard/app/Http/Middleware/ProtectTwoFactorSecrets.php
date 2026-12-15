<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Toast;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the two-factor secrets away from a borrowed session (docs/09 R10,
 * D60 keeps everyday actions free of password prompts):
 *
 * - the TOTP seed (setup key and QR code) is only shown while two-factor is
 *   being set up; once confirmed, nobody can read it again;
 * - once confirmed, two-factor can't be set up again on top (Fortify's
 *   `force`, which would silently replace the secret and the recovery codes
 *   without any event): it has to be turned off first, which is audited,
 *   mailed and signs out the other sessions;
 * - recovery codes are shown or regenerated only within 15 minutes of
 *   signing in with a credential, or of confirming two-factor.
 *
 * Fortify registers these routes itself, so they are matched by name.
 */
final class ProtectTwoFactorSecrets
{
    public const int RECENT_SECONDS = 15 * 60;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($request->routeIs('two-factor.secret-key', 'two-factor.qr-code') && $user->two_factor_confirmed_at !== null) {
            return new JsonResponse(['message' => 'The setup key is only shown while you set up two-factor sign-in.'], 403);
        }

        if ($request->routeIs('two-factor.enable') && $user->two_factor_confirmed_at !== null) {
            return $this->refuse($request, 'Two-factor sign-in is already on. Turn it off first to set it up again.', 409);
        }

        if ($request->routeIs('two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes') && ! $this->recent($request, $user)) {
            return $this->refuse($request, 'Recovery codes are shown only within 15 minutes of signing in. Sign out and in again to see them.', 423);
        }

        return $next($request);
    }

    private function refuse(Request $request, string $message, int $status): Response
    {
        if ($request->isMethod('GET') || $request->expectsJson()) {
            return new JsonResponse(['message' => $message], $status);
        }

        Toast::error($message);

        return back();
    }

    private function recent(Request $request, User $user): bool
    {
        $confirmed = $user->two_factor_confirmed_at;

        return EnsureSessionIsCurrent::signedInWithin($request, self::RECENT_SECONDS)
            || ($confirmed !== null && $confirmed->getTimestamp() >= now()->getTimestamp() - self::RECENT_SECONDS);
    }
}
