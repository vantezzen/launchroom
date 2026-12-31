<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Protocol\V1\RouteSpec;
use App\Enums\ServerRole;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Services\Daemon\ClientCertificateAuthority;
use App\Services\Daemon\DaemonEdgeSecret;
use App\Services\Instance\DashboardOrigin;
use App\Support\Crypto\IngressSecretSealer;
use App\Support\Hostname;
use App\Support\Network\IpClassifier;
use Illuminate\Support\Facades\Log;

/**
 * The dashboard's own "system routes" (docs/05 §4, §4.1, docs/11 §2): on the
 * control-plane server, the daemon's Caddy routes the dashboard's hosts to
 * the dashboard container's loopback port (`launchroom.control_plane.dashboard_upstream`,
 * e.g. 127.0.0.1:8000). They are ordinary routes with an address upstream,
 * so the daemon needs nothing new. The hosts belong to the dashboard: an app
 * domain claiming one loses it here.
 *
 * Hosts: the canonical origin's, every earlier origin's that still answers
 * (redirects, launchroomd's fallback; DashboardOrigin::legacy()) and a new
 * domain while Settings → Dashboard domain verifies it (only once its DNS
 * points here, so Caddy's first ACME attempt can succeed). `*.localhost`
 * hosts use Caddy's internal CA in a second route (one TLS mode per route).
 *
 * Off when no upstream is configured (dev, tests); IP hosts are skipped (no
 * certificate for them).
 *
 * Client certificates (mTLS, D50, docs/03 §4.3): while the instance checks
 * them, both system routes carry `clientAuth` (mode, the trusted CAs, the
 * edge secret sealed to this server), so every origin, old and new, asks
 * for and verifies them. Only for a launchroomd that announces
 * `clientCertificates`.
 */
final readonly class DashboardRoute
{
    /** Fixed id (the ULID part spells "DASH"); app routes use domain ULIDs. */
    public const string ID = 'rt_0000000000000000000000DASH';

    /** The `*.localhost` hosts (internal CA). */
    public const string LOCAL_ID = 'rt_0000000000000000000001DASH';

    public function __construct(
        private DashboardOrigin $origin,
        private ClientCertificateAuthority $authority,
        private DaemonEdgeSecret $edgeSecret,
    ) {}

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        $candidates = [
            $this->origin->canonicalHost(),
            ...array_map(static fn (array $legacy): string => $legacy['host'], $this->origin->legacy()),
            $this->origin->pendingHost(),
        ];

        $hosts = [];

        foreach ($candidates as $host) {
            if (is_string($host) && Hostname::isValid($host = strtolower($host)) && ! in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * @param  list<RouteSpec>  $routes
     * @return list<RouteSpec>
     */
    public function apply(Server $server, array $routes): array
    {
        if (! $server->is_control_plane || ! $server->hasRole(ServerRole::Edge)) {
            return $routes;
        }

        $system = $this->routes($server);

        if ($system === []) {
            return $routes;
        }

        $hosts = $this->hosts();
        $others = [];

        foreach ($routes as $route) {
            $kept = array_values(array_diff($route->hosts, $hosts));

            if ($kept === []) {
                continue;
            }

            $others[] = $kept === $route->hosts ? $route : $route->withHosts($kept);
        }

        return [...$system, ...$others];
    }

    /**
     * The dashboard's own routes on $server. Alone they are all the old
     * server still serves after launchroom moved: the page that says where
     * it went (docs/14 §13.4).
     *
     * @return list<RouteSpec>
     */
    public function routes(Server $server): array
    {
        $upstream = config('launchroom.control_plane.dashboard_upstream');
        $hosts = $this->hosts();

        if ($hosts === [] || ! is_string($upstream) || ! IpClassifier::isAddressPort($upstream)) {
            return [];
        }

        $public = array_values(array_filter($hosts, static fn (string $host): bool => ! Hostname::isLocal($host)));
        $local = array_values(array_filter($hosts, Hostname::isLocal(...)));
        $system = [];

        $clientAuth = $this->clientAuth($server);

        if ($public !== []) {
            $system[] = new RouteSpec(self::ID, $public, 'acme', [['address' => $upstream]], clientAuth: $clientAuth);
        }

        if ($local !== []) {
            $system[] = new RouteSpec(self::LOCAL_ID, $local, 'internal', [['address' => $upstream]], clientAuth: $clientAuth);
        }

        return $system;
    }

    /**
     * @return array{mode: string, caCertificates: list<string>, edgeSecret: array{sealed: string, fingerprint: string}}|null
     */
    private function clientAuth(Server $server): ?array
    {
        $mode = InstanceSettings::current()->clientCertificateMode();

        if (! $mode->checks()) {
            return null;
        }

        $secret = $this->edgeSecret->current();

        // Provisioned when the mode was switched on (SetClientCertificateMode).
        // Without it the dashboard trusts no fingerprint header, so leaving
        // client auth out refuses certificate-only requests (fail closed).
        if ($secret === null) {
            Log::error('Client certificates are on but the edge secret is missing; the edge does not ask for certificates.');

            return null;
        }

        return [
            'mode' => $mode->value,
            'caCertificates' => $this->authority->trusted(),
            'edgeSecret' => [
                'sealed' => IngressSecretSealer::seal($server->sealing_public_key, $server->public_id, IngressSecretSealer::CLIENT_AUTH, ['secret' => $secret]),
                // Stable across renders (sealing is randomized): the secret bound to this server's key.
                'fingerprint' => hash_hmac('sha256', $server->public_id.'|'.$server->sealing_public_key, $secret),
            ],
        ];
    }
}
