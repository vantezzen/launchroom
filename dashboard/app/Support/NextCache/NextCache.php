<?php

declare(strict_types=1);

namespace App\Support\NextCache;

/**
 * The shared Next.js cache (D155): one Valkey node with the cache flavour
 * per Next.js app, added with the staged change that takes the app above
 * one replica and connected with the `next-cache` style. The app's build
 * gets LAUNCHROOM_NEXT_CACHE=redis (the launchroom adapter then installs its
 * cacheHandler and cacheHandlers), its containers LAUNCHROOM_NEXT_CACHE_URL.
 */
final class NextCache
{
    /** Build variable that turns the adapter's handlers on. */
    public const string BUILD_VARIABLE = 'LAUNCHROOM_NEXT_CACHE';

    public const string BUILD_VALUE = 'redis';

    /** Runtime variable with the cache's address and password. */
    public const string URL_VARIABLE = 'LAUNCHROOM_NEXT_CACHE_URL';

    /** Valkey's maxmemory: entries beyond it are evicted, least recently used first. */
    public const int MEMORY_MB = 64;

    /** The node's container limit: the cache plus Valkey's own 10 MB or so, with room for fragmentation. */
    public const int CONTAINER_MEMORY_MB = 128;

    /** A preview's cache: short-lived and lightly used, so half the size (RS design §1). */
    public const int PREVIEW_MEMORY_MB = 32;

    public const int PREVIEW_CONTAINER_MEMORY_MB = 64;

    public const float CPUS = 0.5;

    /** The plan decision of the launchroom Next.js adapter (daemon presets.NextAdapterDecision). */
    public const string ADAPTER_DECISION = 'deployment-adapter';

    /** Why Review & apply shows the new node. */
    public static function reason(string $app): string
    {
        return "Added because {$app} runs more than one replica: its replicas share cached pages and revalidateTag through it.";
    }

    /** Why Review & apply shows the app rebuilding. */
    public static function rebuildReason(string $cache): string
    {
        return "Builds once more so its replicas use {$cache} as their shared Next.js cache.";
    }
}
