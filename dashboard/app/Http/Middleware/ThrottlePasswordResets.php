<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route throttles for Fortify's forgot-password and reset-password POSTs
 * (docs/09 R10), which Fortify registers without a limiter: 5 per minute per
 * client IP and 10 per hour per address. Matched by route name, so it works
 * with cached routes. Lockouts are logged (IP only, no address).
 */
final class ThrottlePasswordResets
{
    public const int PER_IP_PER_MINUTE = 5;

    public const int PER_EMAIL_PER_HOUR = 10;

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->routeIs('password.email', 'password.update')) {
            return $next($request);
        }

        $email = User::normalizeEmail($request->string('email')->toString());
        $limits = [
            ['password-reset|ip:'.$request->ip(), self::PER_IP_PER_MINUTE, 60],
            ['password-reset|email:'.hash('sha256', $email), self::PER_EMAIL_PER_HOUR, 3600],
        ];

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                Log::warning('Password reset requests throttled.', ['ip' => $request->ip()]);

                throw ValidationException::withMessages([
                    'email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
                ])->status(429);
            }
        }

        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return $next($request);
    }
}
