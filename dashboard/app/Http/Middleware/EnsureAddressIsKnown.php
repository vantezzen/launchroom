<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Http\Request;

/**
 * The `verified` route middleware: lets in accounts with a proven address
 * and accounts an inviter vouched for (docs/09 R10). It only opens the
 * dashboard; whatever needs the address itself checks hasVerifiedEmail().
 */
final readonly class EnsureAddressIsKnown
{
    public function __construct(
        private EnsureEmailIsVerified $verified,
    ) {}

    public function handle(Request $request, Closure $next, ?string $redirectToRoute = null): mixed
    {
        $user = $request->user();

        return $user instanceof User && $user->email_vouched_at !== null
            ? $next($request)
            : $this->verified->handle($request, $next, $redirectToRoute);
    }
}
