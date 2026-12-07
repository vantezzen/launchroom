<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Routing\RouteFamily;
use App\Services\Instance\DashboardOrigin;
use App\Support\Origin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the canonical dashboard origin to the request (DashboardOrigin)
 * and keeps earlier origins working after Settings → Dashboard domain
 * switched it (docs/05 §4.1, D43):
 *
 * - launchroomd's endpoints (daemon API, preview forward auth, the registry
 *   realm, the domain test request, `/up`) are answered on every earlier
 *   origin for good: it is every server's fallback URL;
 * - the public API, the CLI's endpoints, GitHub webhooks and the installer
 *   script are answered there during the transition window
 *   (`launchroom.dashboard.transition_days`);
 * - everything else, and the rest once the window is over, gets a 308 to the
 *   same path on the canonical origin (`no-store`, so a later "Switch back"
 *   never meets a cached redirect loop).
 *
 * A new domain that is still being verified only answers the test request
 * and `/up`; browsers there go to the canonical origin. Hosts that are none
 * of these (loopback for the control plane's own launchroomd, dev hostnames)
 * pass unchanged. Reverb (`/app/*`) and Headscale's paths never reach PHP:
 * FrankenPHP proxies them for every host.
 */
final readonly class UseDashboardOrigin
{
    /** The session cookie's prefix on plain-http loopback origins (D141). */
    public const string LOOPBACK_COOKIE_PREFIX = 'loopback-';

    public function __construct(
        private DashboardOrigin $origin,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->origin->apply();

        $host = strtolower($request->getHost());

        if (self::isTunnel($request)) {
            // The dashboard through an SSH tunnel to its loopback port
            // (side-by-side installs, D141): WebKit (Safari) drops Secure
            // cookies on http://localhost, so the session and XSRF cookies
            // lose Secure and the `__Host-` prefix (which requires it) here
            // only (docs/09 R52).
            config([
                'session.secure' => false,
                'session.cookie' => self::LOOPBACK_COOKIE_PREFIX.DashboardOrigin::baseCookieName(config()->string('session.cookie')),
            ]);
        }

        if ($host === $this->origin->canonicalHost() || Origin::isLoopback($host)) {
            return $next($request);
        }

        $family = RouteFamily::of($request);

        if ($host === $this->origin->pendingHost()) {
            return $family->answersOnPendingOrigin() ? $next($request) : $this->redirect($request);
        }

        foreach ($this->origin->legacy() as $legacy) {
            if ($legacy['host'] !== $host) {
                continue;
            }

            if ($family->answersOnEveryOrigin()
                || ($legacy['until']->isFuture() && $family->answersDuringOriginTransition())) {
                return $next($request);
            }

            return $this->redirect($request);
        }

        return $next($request);
    }

    /**
     * A plain-http request a browser sent straight to the dashboard's
     * loopback port, as an SSH tunnel delivers it. Decided from what a proxy
     * can't make up: the raw Host header (never X-Forwarded-Host, which
     * getHost() reads from a trusted proxy) names a loopback host, the
     * connection itself isn't TLS (never X-Forwarded-Proto), and no
     * forwarding header is present at all. launchroomd's Caddy sets
     * X-Forwarded-For, -Proto and -Host on every request it proxies and
     * routes only the hosts of its routes, so nothing it forwards qualifies,
     * whatever Host or X-Forwarded-* a client sent; the port itself is
     * published on 127.0.0.1 only.
     */
    public static function isTunnel(Request $request): bool
    {
        $host = (string) $request->headers->get('host', '');
        $host = (string) preg_replace('/:\d+$/', '', $host);

        $https = $request->server->get('HTTPS');

        if (! Origin::isLoopback($host) || ($https && (! is_string($https) || strtolower($https) !== 'off'))) {
            return false;
        }

        return array_all(
            ['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-host', 'x-forwarded-port', 'x-forwarded-prefix', 'forwarded', 'x-real-ip'],
            fn (string $header): bool => ! $request->headers->has($header),
        );
    }

    private function redirect(Request $request): Response
    {
        return redirect()->away($this->origin->canonical().$request->getRequestUri(), 308)
            ->withHeaders(['Cache-Control' => 'no-store']);
    }
}
