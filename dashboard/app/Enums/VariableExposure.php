<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a variable is visible: at runtime, at build time, or both
 * (docs/06 §3.3). Computed from the key; overridable per variable.
 */
enum VariableExposure: string
{
    case Runtime = 'runtime';
    case Build = 'build';
    case Both = 'both';

    /**
     * Framework-inlined prefixes: values are baked into browser bundles at
     * build time (and readable by anyone), so they are build+runtime and can
     * never be secrets.
     */
    public const array BROWSER_INLINED_PREFIXES = ['NEXT_PUBLIC_', 'VITE_', 'PUBLIC_', 'REACT_APP_', 'EXPO_PUBLIC_', 'GATSBY_'];

    /** Prefixes that stay runtime-only although they look public (Nitro reads them at runtime). */
    public const array RUNTIME_PREFIXES = ['NUXT_PUBLIC_'];

    /** Known keys read by build tooling or imported application modules. */
    public const array BUILD_TOOLING_KEYS = [
        'SENTRY_AUTH_TOKEN', 'SENTRY_ORG', 'SENTRY_PROJECT',
        'NODE_OPTIONS', 'NPM_TOKEN', 'COMPOSER_AUTH', 'PIP_INDEX_URL', 'UV_INDEX_URL',
        // Next.js encrypts server action closures with it at build time;
        // launchroom generates it once per service (GenerateDeclaredSecrets, OD5).
        // AUTH_SECRET/NEXTAUTH_SECRET are runtime-only (OD5): launchroom
        // generates them per environment, and in the build key they would
        // make every environment build its own image. An app that reads one
        // while building gets the "available at build time" fix.
        'NEXT_SERVER_ACTIONS_ENCRYPTION_KEY',
        // Turns on the launchroom adapter's shared cache handlers (D155);
        // the adapter reads it in next build.
        'LAUNCHROOM_NEXT_CACHE',
    ];

    public const array BUILD_TOOLING_PREFIXES = ['NPM_CONFIG_', 'BUNDLE_'];

    public static function classify(string $key): self
    {
        $upper = strtoupper($key);

        foreach (self::RUNTIME_PREFIXES as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                return self::Runtime;
            }
        }

        if (self::isBrowserInlined($key) || in_array($upper, self::BUILD_TOOLING_KEYS, true)) {
            return self::Both;
        }

        foreach (self::BUILD_TOOLING_PREFIXES as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                return self::Both;
            }
        }

        return self::Runtime;
    }

    public static function effective(string $key, ?self $override): self
    {
        return $override ?? self::classify($key);
    }

    public static function isBrowserInlined(string $key): bool
    {
        $upper = strtoupper($key);

        foreach (self::RUNTIME_PREFIXES as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                return false;
            }
        }

        return array_any(self::BROWSER_INLINED_PREFIXES, fn (string $prefix): bool => str_starts_with($upper, $prefix));
    }

    public function includesBuild(): bool
    {
        return $this !== self::Runtime;
    }

    public function includesRuntime(): bool
    {
        return $this !== self::Build;
    }
}
