<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/**
 * NodeState `routes[]` (edge servers only): hosts → upstreams that reference
 * workloads of the same NodeState (`{workload, port}`) or mesh addresses.
 * `tls`: `acme` | `on_demand` | `internal` | `wildcard` (DNS-01, docs/05 §5).
 * `clientAuth` (the dashboard's system routes only, daemons with the
 * `clientCertificates` feature): client certificates for /daemon/v1 (mTLS,
 * docs/03 §4.3); the edge secret is sealed, so renders compare its
 * fingerprint. `waf` (edges with the `waf` feature, docs/03 §13.3): the
 * web firewall's typed settings; omitted means off. `stopped` (edges with
 * the `serviceStop` feature, D68): the service was stopped in launchroom;
 * the edge answers with its "stopped" page and the route has no upstreams.
 * `service` and `upstreams[].server` (edges with the `requestTrace` feature,
 * docs/23 §5): the route's service instance and the server behind each
 * address upstream, written into the request trace. `redirect`, `paths`,
 * `allowFrom` and `protection.except` (edges with the `routeRules` feature,
 * D126-D128): a "Redirect to URL" route (no upstreams), path prefixes
 * routed to other services' upstreams, the client ranges allowed in, and
 * path prefixes that skip forward auth (webhooks). `rateLimit` (edges with
 * the `rateLimit` feature, D147): requests per visitor, never on redirect,
 * stopped or maintenance routes. `static` (edges with the `edgeStatic`
 * feature, D149): the route serves a static site's files (no upstreams),
 * and a path's `static` serves that path from one. `botCheck` (edges with
 * the `botCheck` feature, D158): browser-looking visitors that haven't
 * passed see a short check page first (`on`), or are only counted
 * (`log`); never on redirect, stopped, maintenance, protected or
 * client-certificate routes.
 */
final class RouteSpec extends Data
{
    /**
     * @param  list<string>  $hosts
     * @param  list<array{workload: string, port: int}|array{address: string, server?: string}>  $upstreams
     * @param  array<string, string>|null  $headers  values must not contain { or }
     * @param  array{forwardAuth: array{url: string, stripHeaders?: list<string>}, except?: list<string>}|null  $protection  preview or environment protection (forward auth to the dashboard, docs/06 §5)
     * @param  array{mode: string, caCertificates: list<string>, edgeSecret: array{sealed: string, fingerprint: string}}|null  $clientAuth
     * @param  array{mode: string, paranoia?: int, inspectBodyKiB?: int, exclusions?: list<array{rule: int, path?: string, target?: string}>, uninspectedBodies?: list<string>}|null  $waf
     * @param  array{url: string, status: int, keepPath?: bool}|null  $redirect
     * @param  list<array{prefix: string, upstreams: list<array{workload: string, port: int}|array{address: string, server?: string}>, strip?: bool, service?: string, static?: array{site: string, spa?: true, base?: string, fallback?: list<string>}}>|null  $paths  longest prefix first
     * @param  list<string>|null  $allowFrom  canonical client prefixes ("203.0.113.7/32")
     * @param  array{mode: string, rules: list<array{prefix?: string, requests: int, windowSeconds: int}>, except?: list<string>}|null  $rateLimit
     * @param  array{mode: string, except?: list<string>}|null  $botCheck
     */
    public function __construct(
        public string $id,
        public array $hosts,
        public string $tls,
        public array $upstreams,
        public ?string $redirectWwwTo = null,
        public ?array $headers = null,
        public ?array $protection = null,
        /** `round_robin` (default when null) or `prefer_local` (docs/05 §4). */
        public ?string $loadBalancing = null,
        public ?array $clientAuth = null,
        public ?array $waf = null,
        public bool $stopped = false,
        /** `sin_` id of the route's service instance; null for the dashboard's own routes. */
        public ?string $service = null,
        public ?array $redirect = null,
        public ?array $paths = null,
        public ?array $allowFrom = null,
        /** Edges with the `finalCopy` feature (D145): the service is held while Copy latest data runs; the edge answers with its maintenance page and the route has no upstreams. */
        public bool $maintenance = false,
        public ?array $rateLimit = null,
        public ?RouteStatic $static = null,
        public ?array $botCheck = null,
        /** Edges with the `edgeAssets` feature (D171): the app's hashed files, served by the edge. */
        public ?RouteAssets $assets = null,
    ) {}

    public static function fromProtocol(object $wire): self
    {
        $upstreams = array_map(self::upstreamFromProtocol(...), Wire::objects($wire, 'upstreams'));

        $protection = null;
        $forwardAuth = isset($wire->protection) && is_object($wire->protection) && isset($wire->protection->forwardAuth) && is_object($wire->protection->forwardAuth)
            ? $wire->protection->forwardAuth
            : null;

        if ($forwardAuth !== null) {
            $strip = Wire::strings($forwardAuth, 'stripHeaders');
            $protectionWire = Wire::object($wire, 'protection');
            $except = $protectionWire === null ? null : Wire::strings($protectionWire, 'except');
            $protection = [
                'forwardAuth' => ['url' => Wire::string($forwardAuth, 'url'), ...($strip === null ? [] : ['stripHeaders' => $strip])],
                ...($except === null || $except === [] ? [] : ['except' => $except]),
            ];
        }

        $clientAuth = null;

        if (isset($wire->clientAuth) && is_object($wire->clientAuth) && isset($wire->clientAuth->edgeSecret) && is_object($wire->clientAuth->edgeSecret)) {
            $sealed = Wire::string($wire->clientAuth->edgeSecret, 'sealed');
            $clientAuth = [
                'mode' => Wire::string($wire->clientAuth, 'mode'),
                'caCertificates' => Wire::strings($wire->clientAuth, 'caCertificates') ?? [],
                'edgeSecret' => ['sealed' => $sealed, 'fingerprint' => hash('sha256', $sealed)],
            ];
        }

        $waf = null;
        $wafWire = Wire::object($wire, 'waf');

        if ($wafWire !== null) {
            $exclusions = array_map(static fn (object $x): array => array_filter([
                'rule' => Wire::int($x, 'rule'),
                'path' => Wire::nullableString($x, 'path'),
                'target' => Wire::nullableString($x, 'target'),
            ], static fn (mixed $value): bool => $value !== null), Wire::objects($wafWire, 'exclusions'));
            $bodies = Wire::strings($wafWire, 'uninspectedBodies') ?? [];
            $paranoia = Wire::nullableInt($wafWire, 'paranoia');
            $body = Wire::nullableInt($wafWire, 'inspectBodyKiB');
            $waf = [
                'mode' => Wire::string($wafWire, 'mode'),
                ...($paranoia === null ? [] : ['paranoia' => $paranoia]),
                ...($body === null ? [] : ['inspectBodyKiB' => $body]),
                ...($exclusions === [] ? [] : ['exclusions' => $exclusions]),
                ...($bodies === [] ? [] : ['uninspectedBodies' => $bodies]),
            ];
        }

        $redirect = null;
        $redirectWire = Wire::object($wire, 'redirect');

        if ($redirectWire !== null) {
            $redirect = [
                'url' => Wire::string($redirectWire, 'url'),
                'status' => Wire::int($redirectWire, 'status'),
                ...(Wire::nullableBool($redirectWire, 'keepPath') === true ? ['keepPath' => true] : []),
            ];
        }

        $paths = array_map(static function (object $path): array {
            $service = Wire::nullableString($path, 'service');
            $static = Wire::object($path, 'static');

            return [
                'prefix' => Wire::string($path, 'prefix'),
                'upstreams' => array_map(self::upstreamFromProtocol(...), Wire::objects($path, 'upstreams')),
                ...(Wire::nullableBool($path, 'strip') === true ? ['strip' => true] : []),
                ...($service === null ? [] : ['service' => $service]),
                ...($static === null ? [] : ['static' => RouteStatic::fromProtocol($static)->toProtocol()]),
            ];
        }, Wire::objects($wire, 'paths'));
        $allowFrom = Wire::strings($wire, 'allowFrom');
        $rateLimit = null;
        $rateLimitWire = Wire::object($wire, 'rateLimit');

        if ($rateLimitWire !== null) {
            $except = Wire::strings($rateLimitWire, 'except');
            $rateLimit = [
                'mode' => Wire::string($rateLimitWire, 'mode'),
                'rules' => array_map(static function (object $rule): array {
                    $prefix = Wire::nullableString($rule, 'prefix');

                    return [
                        ...($prefix === null ? [] : ['prefix' => $prefix]),
                        'requests' => Wire::int($rule, 'requests'),
                        'windowSeconds' => Wire::int($rule, 'windowSeconds'),
                    ];
                }, Wire::objects($rateLimitWire, 'rules')),
                ...($except === null || $except === [] ? [] : ['except' => $except]),
            ];
        }

        $botCheck = null;
        $botCheckWire = Wire::object($wire, 'botCheck');

        if ($botCheckWire !== null) {
            $except = Wire::strings($botCheckWire, 'except');
            $botCheck = [
                'mode' => Wire::string($botCheckWire, 'mode'),
                ...($except === null || $except === [] ? [] : ['except' => $except]),
            ];
        }

        $static = Wire::object($wire, 'static');
        $assets = Wire::object($wire, 'assets');

        return new self(
            Wire::string($wire, 'id'),
            Wire::strings($wire, 'hosts') ?? [],
            Wire::string($wire, 'tls'),
            $upstreams,
            Wire::nullableString($wire, 'redirectWwwTo'),
            Wire::stringMap($wire, 'headers'),
            $protection,
            Wire::nullableString($wire, 'loadBalancing'),
            $clientAuth,
            $waf,
            Wire::nullableBool($wire, 'stopped') ?? false,
            Wire::nullableString($wire, 'service'),
            $redirect,
            $paths === [] ? null : $paths,
            $allowFrom === null || $allowFrom === [] ? null : $allowFrom,
            Wire::nullableBool($wire, 'maintenance') ?? false,
            $rateLimit,
            $static === null ? null : RouteStatic::fromProtocol($static),
            $botCheck,
            $assets === null ? null : RouteAssets::fromProtocol($assets),
        );
    }

    /**
     * @return array{workload: string, port: int}|array{address: string, server?: string}
     */
    private static function upstreamFromProtocol(object $upstream): array
    {
        if (Wire::nullableString($upstream, 'address') === null) {
            return ['workload' => Wire::string($upstream, 'workload'), 'port' => Wire::int($upstream, 'port')];
        }

        $server = Wire::nullableString($upstream, 'server');

        return ['address' => Wire::string($upstream, 'address'), ...($server === null ? [] : ['server' => $server])];
    }

    /**
     * A copy serving only $hosts; the www redirect is kept while its target
     * is still one of them. Withers clone, so no field is lost on the way.
     *
     * @param  list<string>  $hosts
     */
    public function withHosts(array $hosts): self
    {
        $copy = clone $this;
        $copy->hosts = $hosts;
        $copy->redirectWwwTo = in_array($this->redirectWwwTo, $hosts, true) ? $this->redirectWwwTo : null;

        return $copy;
    }

    public function withTls(string $tls): self
    {
        $copy = clone $this;
        $copy->tls = $tls;

        return $copy;
    }

    public function withHeader(string $name, string $value): self
    {
        $copy = clone $this;
        $copy->headers = [...($this->headers ?? []), $name => $value];

        return $copy;
    }

    /**
     * @param  array{mode: string, paranoia?: int, inspectBodyKiB?: int, exclusions?: list<array{rule: int, path?: string, target?: string}>, uninspectedBodies?: list<string>}|null  $waf
     */
    public function withWaf(?array $waf): self
    {
        $copy = clone $this;
        $copy->waf = $waf;

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return $this->wire(false);
    }

    /**
     * The wire shape with the sealed edge secret replaced by its fingerprint.
     *
     * @return array<string, mixed>
     */
    public function toFingerprint(): array
    {
        return $this->wire(true);
    }

    /**
     * @return array<string, mixed>
     */
    private function wire(bool $fingerprint): array
    {
        $wire = ['id' => $this->id, 'hosts' => $this->hosts, 'tls' => $this->tls];

        if ($this->redirectWwwTo !== null) {
            $wire['redirectWwwTo'] = $this->redirectWwwTo;
        }

        $wire['upstreams'] = $this->upstreams;

        if ($this->headers !== null) {
            // A map: `{}` when empty (protocol/README.md).
            $wire['headers'] = (object) $this->headers;
        }

        if ($this->protection !== null) {
            $wire['protection'] = $this->protection;
        }

        if ($this->loadBalancing !== null) {
            $wire['loadBalancing'] = $this->loadBalancing;
        }

        if ($this->clientAuth !== null) {
            $secret = $this->clientAuth['edgeSecret'];
            $wire['clientAuth'] = [
                'mode' => $this->clientAuth['mode'],
                'caCertificates' => $this->clientAuth['caCertificates'],
                'edgeSecret' => $fingerprint ? ['fingerprint' => $secret['fingerprint']] : ['sealed' => $secret['sealed']],
            ];
        }

        if ($this->waf !== null) {
            $wire['waf'] = $this->waf;
        }

        if ($this->stopped) {
            $wire['stopped'] = true;
        }

        if ($this->maintenance) {
            $wire['maintenance'] = true;
        }

        if ($this->service !== null) {
            $wire['service'] = $this->service;
        }

        if ($this->redirect !== null) {
            $wire['redirect'] = $this->redirect;
        }

        if ($this->paths !== null && $this->paths !== []) {
            $wire['paths'] = $this->paths;
        }

        if ($this->allowFrom !== null && $this->allowFrom !== []) {
            $wire['allowFrom'] = $this->allowFrom;
        }

        if ($this->rateLimit !== null) {
            $wire['rateLimit'] = $this->rateLimit;
        }

        if ($this->static instanceof RouteStatic) {
            $wire['static'] = $this->static->toProtocol();
        }

        if ($this->botCheck !== null) {
            $wire['botCheck'] = $this->botCheck;
        }

        if ($this->assets instanceof RouteAssets) {
            $wire['assets'] = $this->assets->toProtocol();
        }

        return $wire;
    }
}
