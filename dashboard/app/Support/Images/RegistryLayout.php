<?php

declare(strict_types=1);

namespace App\Support\Images;

use App\Support\Protocol\Grammar;

/**
 * Where things live in launchroom's registry (docs/04 §5 "Mirrors", docs/05 §6):
 *
 * - built images: `<registry>/apps/<service id lowercased>@sha256:…` ({@see AppImage});
 * - BuildKit caches: `<registry>/cache/<service id lowercased>` (launchroomd);
 * - upstream images through Zot's pull-through mirror:
 *   `<registry>/mirror/<upstream registry>/<repository>@sha256:…`, only for
 *   the registries in {@see MIRRORED};
 * - images of every other registry, copied by the dashboard into the team's
 *   mirror path `mirror/team_<id>/<host>/<repository>` (D91 with the team's
 *   sign-in details, D129 anonymously for public hosts).
 *
 * Enrollment, Zot's config (sync destinations, retention), registry token
 * scopes and manifest lookups all derive from here, so they can't disagree.
 */
final class RegistryLayout
{
    public const string APPS = 'apps';

    public const string MIRROR = 'mirror';

    public const string CACHE = 'cache';

    /** Upstream registries Zot mirrors on demand, with their API URL. */
    public const array MIRRORED = [
        'docker.io' => 'https://registry-1.docker.io',
        'ghcr.io' => 'https://ghcr.io',
    ];

    /** What a manifest HEAD accepts: multi-arch indexes first, so digests are the multi-arch ones. */
    public const array MANIFEST_ACCEPT = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
        'application/vnd.oci.image.manifest.v1+json',
        'application/vnd.docker.distribution.manifest.v2+json',
    ];

    /** The registry host with a trailing slash (`127.0.0.1:5000/`), which both prefixes start with. */
    public static function registry(): string
    {
        return self::host().'/';
    }

    /**
     * The registry address Docker on every server pulls from: a protocol
     * constant (launchroomd's policy floor only runs images under it), sent
     * as the enrollment's registry address.
     */
    public static function host(): string
    {
        return Grammar::REGISTRY_ADDRESS;
    }

    /** Where built images are pushed, with a trailing slash (`127.0.0.1:5000/apps/`). */
    public static function appsPrefix(): string
    {
        return self::registry().self::APPS.'/';
    }

    public static function mirrorPrefix(): string
    {
        return self::registry().self::MIRROR;
    }

    /** The mirror repository an upstream image is pulled through (`mirror/docker.io/library/postgres`). */
    public static function mirrorRepository(ImageReference $reference): string
    {
        return strtolower(self::MIRROR.'/'.$reference->registry.'/'.$reference->repository);
    }

    /**
     * Name suffixes that never belong to a public registry (D129): local
     * names, the reserved test and documentation domains, reverse DNS.
     */
    private const array PRIVATE_SUFFIXES = ['localhost', 'local', 'internal', 'lan', 'home', 'corp', 'intranet', 'private', 'home.arpa', 'arpa', 'test', 'example', 'invalid', 'onion'];

    /**
     * Whether launchroom may read images from $host without sign-in details
     * (D129): a public DNS name with a dot and no port, never an IP address or
     * a local name. Only the name is judged here; every request still goes
     * through SafeHttpClient, which refuses names that resolve to private,
     * loopback or link-local addresses.
     */
    public static function isPublicHost(string $host): bool
    {
        $host = strtolower($host);

        if (strlen($host) > 253 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host) !== 1) {
            return false;
        }

        // The last label is a top-level domain: never all digits (an IPv4 address).
        if (preg_match('/\.[a-z][a-z0-9-]*$/D', $host) !== 1) {
            return false;
        }

        return array_all(self::PRIVATE_SUFFIXES, static fn (string $suffix): bool => $host !== $suffix && ! str_ends_with($host, '.'.$suffix));
    }

    /**
     * Whether an image on $host without the team's sign-in details is
     * copied anonymously into the team's mirror path (D129): public hosts
     * the pull-through mirror doesn't serve.
     */
    public static function copiesAnonymously(string $host): bool
    {
        return ! isset(self::MIRRORED[strtolower($host)]) && self::isPublicHost($host);
    }
}
