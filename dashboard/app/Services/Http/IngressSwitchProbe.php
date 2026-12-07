<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Data\Servers\IngressSwitchProbeData;
use App\Models\Server;
use App\Services\Dns\EdgeReachability;
use App\Services\Instance\DashboardOrigin;
use App\Support\Crypto\PublicKeyFormat;
use App\Support\Hostname;
use App\Support\Network\ServerAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * The proof of "Switch now" (D141, docs/05 §4.2): after a side-by-side
 * server's edge moved to 80/443, do both ports answer with *this* server's
 * Caddy? Every edge answers `/.well-known/launchroom/check/<nonce>` on any
 * host with an Ed25519 signature by its server key (EdgeReachability), so a
 * swarm ingress rule or another proxy that still answers is caught.
 *
 * Not a user-influenced fetch (docs/09 R5): the connection is pinned
 * (CURLOPT_RESOLVE) to the server's own public addresses, plus the
 * operator's `launchroom.dashboard.probe_address` for the control-plane
 * server (NAT without hairpinning, dev). No redirects, no proxy, short
 * timeouts, a 4 KiB answer. TLS isn't verified: the certificate may still be
 * on its way (HTTP-01 starts after the switch) and the signature is the proof.
 */
final readonly class IngressSwitchProbe
{
    private const int MAX_RESPONSE_BYTES = 4096;

    public function __construct(
        private Factory $http,
        private DashboardOrigin $origin,
    ) {}

    public function check(Server $server): IngressSwitchProbeData
    {
        $host = $this->host($server);
        $targets = $this->targets($server);

        if ($targets === []) {
            return IngressSwitchProbeData::failed('There is no address to test: this server has no public address yet.');
        }

        foreach ([80 => 'http', 443 => 'https'] as $port => $scheme) {
            $answered = false;
            $passed = false;

            foreach ($targets as $ip) {
                $outcome = $this->attempt($server, $scheme, $port, $host, $ip);

                if ($outcome === true) {
                    $passed = true;
                    break;
                }

                $answered = $answered || $outcome === false;
            }

            if (! $passed) {
                return IngressSwitchProbeData::failed($answered
                    ? "Port {$port} answers, but not from launchroom: something still forwards it, often a Docker swarm service."
                    : "Nothing answered on port {$port} from outside. Check that the old proxy is stopped and that the firewall allows port {$port}.");
            }
        }

        return IngressSwitchProbeData::passed();
    }

    /**
     * The name the check is sent for: the dashboard's for the control-plane
     * server (its certificate is issued in standby), else the server's address.
     */
    public function host(Server $server): string
    {
        $dashboard = $server->is_control_plane ? $this->origin->canonicalHost() : null;

        if ($dashboard !== null && Hostname::isValid($dashboard)) {
            return $dashboard;
        }

        return ServerAddress::ipv4($server->public_ipv4) ?? ServerAddress::ipv6($server->public_ipv6) ?? 'localhost';
    }

    /**
     * @return list<string>
     */
    private function targets(Server $server): array
    {
        $targets = array_filter([ServerAddress::ipv4($server->public_ipv4), ServerAddress::ipv6($server->public_ipv6)]);

        if ($server->is_control_plane) {
            $targets = [...$targets, ...$this->probeAddresses()];
        }

        return array_values(array_unique(array_filter($targets, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
    }

    /**
     * @return bool|null true: this server answered; false: something else answered; null: nothing answered
     */
    private function attempt(Server $server, string $scheme, int $port, string $host, string $ip): ?bool
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $authority = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '['.$host.']' : $host;
        $pin = $host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip);
        $timeout = config()->integer('launchroom.dashboard.probe_timeout_seconds');

        try {
            $response = $this->http
                ->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'verify' => false,
                    'curl' => [CURLOPT_RESOLVE => [$pin]],
                ])
                ->connectTimeout(min(3, $timeout))
                ->timeout($timeout)
                ->accept('application/json')
                ->get($scheme.'://'.$authority.EdgeReachability::PATH.$nonce);
        } catch (ConnectionException) {
            return null;
        } catch (Throwable) {
            return false;
        }

        return $this->signedByServer($response, $server, $host, $nonce);
    }

    private function signedByServer(Response $response, Server $server, string $host, string $nonce): bool
    {
        $body = $response->body();

        if ($response->status() !== 200 || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return false;
        }

        $json = json_decode($body, true);
        $serverId = is_array($json) && is_string($json['serverId'] ?? null) ? $json['serverId'] : null;
        $signature = is_array($json) && is_string($json['signature'] ?? null) ? base64_decode($json['signature'], true) : false;
        $key = PublicKeyFormat::parseEd25519($server->signing_public_key);

        if ($serverId === null || ! hash_equals($server->public_id, $serverId) || $signature === false
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || $key === null || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, EdgeReachability::MESSAGE_PREFIX.strtolower($host)."\n".$nonce, $key);
    }

    /**
     * @return list<string>
     */
    private function probeAddresses(): array
    {
        $address = config('launchroom.dashboard.probe_address');

        if (! is_string($address) || $address === '') {
            return [];
        }

        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return [$address];
        }

        $resolved = gethostbynamel($address);

        return $resolved === false ? [] : $resolved;
    }
}
