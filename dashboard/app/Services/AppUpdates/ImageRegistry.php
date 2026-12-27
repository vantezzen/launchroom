<?php

declare(strict_types=1);

namespace App\Services\AppUpdates;

use App\Data\Protocol\V1\ImageFacts;
use App\Models\Registry\RegistryCredential;
use App\Services\Crypto\SealedColumns;
use App\Services\Http\SafeHttpClient;
use App\Services\Registry\UpstreamAuth;
use App\Services\Registry\UpstreamRegistry;
use App\Services\Registry\UpstreamRegistryError;
use App\Support\Images\ImageReference;
use App\Support\Images\RegistryLayout;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * What the update check asks a registry (docs/04 §14.1), cached so many
 * services of one image cost one lookup: tag lists (6 hours), the digest a
 * tag names (1 hour) and facts about one image (30 days per digest: when
 * it was published, where its source lives).
 *
 * A registry that limits requests (429) is put on hold for an hour: every
 * check for it waits instead of asking again. The team's sign-in details
 * (D91) are used when it has some for the host; they stay inside
 * UpstreamAuth and are never logged or cached.
 */
final readonly class ImageRegistry
{
    public const int TAGS_SECONDS = 6 * 3600;

    public const int DIGEST_SECONDS = 3600;

    public const int FACTS_SECONDS = 30 * 86400;

    public const int HOLD_SECONDS = 3600;

    private const string HUB_API = 'https://hub.docker.com/v2/namespaces/';

    public function __construct(
        private UpstreamRegistry $upstream,
        private SealedColumns $sealed,
        private SafeHttpClient $http,
        private Cache $cache,
    ) {}

    /**
     * How to sign in for $reference: the team's details for its host,
     * anonymous for a public registry host (D129), else null (a local or
     * private host launchroom can't read without sign-in details).
     */
    public function auth(int $teamId, ImageReference $reference): ?UpstreamAuth
    {
        $credential = RegistryCredential::forImage($teamId, $reference);

        if ($credential instanceof RegistryCredential) {
            return new UpstreamAuth($credential->host, $credential->username, (string) $this->sealed->reveal($credential, 'secret'));
        }

        return RegistryLayout::isPublicHost($reference->registry) ? UpstreamAuth::anonymous($reference->registry) : null;
    }

    /**
     * Until when the registry host is on hold after it limited requests.
     */
    public function heldUntil(string $host): ?CarbonImmutable
    {
        $until = $this->cache->get($this->holdKey($host));

        return is_int($until) && $until > time() ? CarbonImmutable::createFromTimestamp($until) : null;
    }

    /**
     * @return list<string>
     *
     * @throws UpstreamRegistryError
     */
    public function tags(UpstreamAuth $auth, ImageReference $reference): array
    {
        /** @var list<string> */
        return $this->remember($auth, 'tags:'.$this->scope($auth, $reference), self::TAGS_SECONDS, fn (): array => $this->upstream->tags($auth, $reference->repository));
    }

    /**
     * @throws UpstreamRegistryError
     */
    public function digest(UpstreamAuth $auth, ImageReference $reference, string $tag): ?string
    {
        $digest = $this->remember($auth, 'digest:'.$this->scope($auth, $reference).':'.$tag, self::DIGEST_SECONDS, fn (): string => $this->upstream->digest($auth, $reference->repository, $tag) ?? '');

        return $digest !== '' ? $digest : null;
    }

    /**
     * When the image behind $tag (at $digest) was published and its source
     * repository, best effort: unknown facts are null, never an error. Docker
     * Hub's tag API answers the date without a pull; other registries' image
     * configs carry `created` and the OCI source label. $withSource reads the
     * config on Docker Hub too (a pull there; only for the running image).
     */
    public function facts(UpstreamAuth $auth, ImageReference $reference, string $tag, string $digest, bool $withSource = false): ReleaseFacts
    {
        $key = 'facts:'.$reference->registry.'/'.$reference->repository.'@'.$digest.($withSource ? ':src' : '');
        $cached = $this->cache->get('app-updates:'.$key);

        if (is_array($cached)) {
            return ReleaseFacts::fromArray($cached);
        }

        $facts = new ReleaseFacts(null, null);

        try {
            if ($reference->registry === 'docker.io') {
                $facts = new ReleaseFacts($this->hubPushedAt($reference, $tag), null);
            }

            if ($reference->registry !== 'docker.io' || $withSource) {
                $config = $this->config($auth, $reference, $digest);
                $facts = new ReleaseFacts($facts->publishedAt ?? $config->publishedAt, $config->source);
            }
        } catch (Throwable) {
            // Facts are decoration: a check without them is still a check.
        }

        $this->cache->put('app-updates:'.$key, $facts->toArray(), self::FACTS_SECONDS);

        return $facts;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     *
     * @throws UpstreamRegistryError
     */
    private function remember(UpstreamAuth $auth, string $key, int $seconds, callable $read): mixed
    {
        $key = 'app-updates:'.$key;

        if ($this->cache->has($key)) {
            return $this->cache->get($key);
        }

        if ($this->heldUntil($auth->host) instanceof CarbonImmutable) {
            throw new UpstreamRegistryError(UpstreamRegistryError::RATE_LIMITED, "{$auth->host} is limiting requests right now. launchroom checks again later.");
        }

        try {
            $value = $read();
        } catch (UpstreamRegistryError $e) {
            if ($e->kind === UpstreamRegistryError::RATE_LIMITED) {
                $this->cache->put($this->holdKey($auth->host), time() + self::HOLD_SECONDS, self::HOLD_SECONDS);
            }

            throw $e;
        }

        $this->cache->put($key, $value, $seconds);

        return $value;
    }

    private function scope(UpstreamAuth $auth, ImageReference $reference): string
    {
        // Another team's sign-in may see other tags (private repositories).
        return $reference->registry.'/'.$reference->repository.($auth->isAnonymous() ? '' : ':'.hash('sha256', $auth->host.'|'.$auth->username));
    }

    private function holdKey(string $host): string
    {
        return 'app-updates:hold:'.$host;
    }

    private function hubPushedAt(ImageReference $reference, string $tag): ?CarbonImmutable
    {
        [$namespace, $name] = str_contains($reference->repository, '/') ? explode('/', $reference->repository, 2) : ['library', $reference->repository];
        $response = $this->http->get(self::HUB_API.rawurlencode($namespace).'/repositories/'.rawurlencode($name).'/tags/'.rawurlencode($tag));

        if (! $response->successful()) {
            return null;
        }

        $at = $response->json('tag_last_pushed') ?? $response->json('last_updated');

        return is_string($at) ? $this->date($at) : null;
    }

    /**
     * The TCP ports the image at $digest declares (`EXPOSE`), lowest first,
     * cached per digest like the other facts. Used to suggest a port before
     * an image service exists (New project → Docker image).
     *
     * @return list<int>
     *
     * @throws UpstreamRegistryError
     */
    public function exposedPorts(UpstreamAuth $auth, ImageReference $reference, string $digest): array
    {
        $key = 'app-updates:ports:'.$reference->registry.'/'.$reference->repository.'@'.$digest;
        $cached = $this->cache->get($key);

        if (is_array($cached)) {
            return array_values(array_filter($cached, is_int(...)));
        }

        $ports = $this->portsOf($this->configDocument($auth, $reference, $digest));
        $this->cache->put($key, $ports, self::FACTS_SECONDS);

        return $ports;
    }

    /**
     * @param  array<array-key, mixed>|null  $config
     * @return list<int>
     */
    private function portsOf(?array $config): array
    {
        $exposed = is_array($config['config'] ?? null) && is_array($config['config']['ExposedPorts'] ?? null) ? $config['config']['ExposedPorts'] : [];
        $ports = [];

        foreach (array_keys($exposed) as $spec) {
            // "80/tcp", "53/udp" or a bare "8080".
            if (preg_match('#^([0-9]{1,5})(?:/(tcp|udp|sctp))?$#D', (string) $spec, $match) === 1 && ($match[2] ?? 'tcp') === 'tcp') {
                $port = (int) $match[1];

                if ($port >= 1 && $port <= 65535) {
                    $ports[] = $port;
                }
            }
        }

        $ports = array_values(array_unique($ports));
        sort($ports);

        return $ports;
    }

    /**
     * How the image at $digest runs (its config's `User` and TCP `EXPOSE`
     * ports), cached per digest. Read before an image service's first
     * rollout, so an image that starts as root gets the capabilities it needs
     * to switch to its own user from the first start (D93, D133) instead of
     * crash-looping until a server reports the facts. Null when the registry
     * has no config for it or the user doesn't fit the protocol.
     *
     * @throws UpstreamRegistryError
     */
    public function imageFacts(UpstreamAuth $auth, ImageReference $reference, string $digest): ?ImageFacts
    {
        $key = 'app-updates:image-facts:'.$reference->registry.'/'.$reference->repository.'@'.$digest;
        $cached = $this->cache->get($key);

        if (is_array($cached)) {
            return $cached === [] ? null : ImageFacts::from($cached);
        }

        $config = $this->configDocument($auth, $reference, $digest);
        $settings = is_array($config) && is_array($config['config'] ?? null) ? $config['config'] : null;
        $user = $settings['User'] ?? '';
        $facts = $settings === null || ! is_string($user) || strlen($user) > 64
            ? null
            : new ImageFacts($user === '' ? null : $user, $this->portsOf($config));
        $this->cache->put($key, $facts?->toArray() ?? [], self::FACTS_SECONDS);

        return $facts;
    }

    /**
     * The Linux platforms the image at $digest is for ("linux/amd64"), from
     * its index, else from its config; empty when it names none. An image
     * the registry no longer has names none either.
     *
     * @return list<string>
     *
     * @throws UpstreamRegistryError when the registry didn't answer
     */
    public function platforms(UpstreamAuth $auth, ImageReference $reference, string $digest): array
    {
        $key = 'app-updates:platforms:'.$reference->registry.'/'.$reference->repository.'@'.$digest;
        $cached = $this->cache->get($key);

        if (is_array($cached)) {
            return array_values(array_filter($cached, is_string(...)));
        }

        try {
            $manifest = $this->upstream->manifest($auth, $reference->repository, $digest);
            $document = $manifest->isIndex() ? json_decode($manifest->bytes, true) : null;
            $children = is_array($document) && is_array($document['manifests'] ?? null) ? array_column(array_filter($document['manifests'], is_array(...)), 'platform') : [];
            $named = $manifest->isIndex() ? $children : [$this->configDocument($auth, $reference, $digest)];
        } catch (UpstreamRegistryError $e) {
            if ($e->kind !== UpstreamRegistryError::NOT_FOUND) {
                throw $e;
            }

            $named = [];
        }

        $platforms = [];

        foreach ($named as $platform) {
            if (is_array($platform) && ($platform['os'] ?? null) === 'linux' && is_string($platform['architecture'] ?? null) && preg_match('/^[a-z0-9_]{1,32}$/D', $platform['architecture']) === 1) {
                $platforms[] = 'linux/'.$platform['architecture'];
            }
        }

        $platforms = array_values(array_unique($platforms));
        $this->cache->put($key, $platforms, self::FACTS_SECONDS);

        return $platforms;
    }

    /**
     * The image config's `created` and source label, through the platform
     * manifest launchroom runs most (linux/amd64, else the first image).
     *
     * @throws UpstreamRegistryError
     */
    private function config(UpstreamAuth $auth, ImageReference $reference, string $digest): ReleaseFacts
    {
        $config = $this->configDocument($auth, $reference, $digest);

        if ($config === null) {
            return new ReleaseFacts(null, null);
        }

        $labels = is_array($config['config'] ?? null) && is_array($config['config']['Labels'] ?? null) ? $config['config']['Labels'] : [];
        $created = $labels['org.opencontainers.image.created'] ?? ($config['created'] ?? null);
        $source = $labels['org.opencontainers.image.source'] ?? null;

        return new ReleaseFacts(is_string($created) ? $this->date($created) : null, is_string($source) ? $source : null);
    }

    /**
     * The image config blob behind $digest (an index resolves to its
     * linux/amd64 image, else the first linux one); null when there is none.
     *
     * @return array<array-key, mixed>|null
     *
     * @throws UpstreamRegistryError
     */
    private function configDocument(UpstreamAuth $auth, ImageReference $reference, string $digest): ?array
    {
        $manifest = $this->upstream->manifest($auth, $reference->repository, $digest);
        $document = json_decode($manifest->bytes, true);

        if ($manifest->isIndex()) {
            $children = is_array($document) && is_array($document['manifests'] ?? null) ? $document['manifests'] : [];
            $child = $this->platformChild($children);

            if ($child === null) {
                return null;
            }

            $document = json_decode($this->upstream->manifest($auth, $reference->repository, $child)->bytes, true);
        }

        $configDigest = is_array($document) && is_array($document['config'] ?? null) ? ($document['config']['digest'] ?? null) : null;

        if (! is_string($configDigest) || ! ImageReference::isDigest($configDigest)) {
            return null;
        }

        return $this->upstream->jsonBlob($auth, $reference->repository, $configDigest);
    }

    /**
     * @param  array<array-key, mixed>  $children
     */
    private function platformChild(array $children): ?string
    {
        $first = null;

        foreach ($children as $child) {
            if (! is_array($child) || ! is_string($child['digest'] ?? null) || ! ImageReference::isDigest($child['digest'])) {
                continue;
            }

            $platform = is_array($child['platform'] ?? null) ? $child['platform'] : [];

            if (($platform['os'] ?? null) !== 'linux') {
                continue;
            }

            if (($platform['architecture'] ?? null) === 'amd64') {
                return $child['digest'];
            }

            $first ??= $child['digest'];
        }

        return $first;
    }

    private function date(string $value): ?CarbonImmutable
    {
        try {
            $date = CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }

        // Reproducible builds stamp 1970 (SOURCE_DATE_EPOCH = 0): unknown.
        return $date->year < 2000 ? null : $date;
    }
}
