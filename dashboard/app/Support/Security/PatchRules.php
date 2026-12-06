<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Data\Protocol\V1\SecurityPatch;
use App\Support\Protocol\Grammar;

/**
 * What a build can patch (D140, docs/04 §15), as launchroomd checks it
 * (protocol SecurityPatch): npm and Composer packages, and the runtimes
 * Railpack installs (`binary` node, python, ruby; Go's `stdlib`), from a
 * release version to a fixed one on the same line. AutoFix asks it before
 * it promises a fix, and the build side encodes the patch with it.
 *
 * PHP and FrankenPHP are fixed by the rebuild itself (REBUILDS): Railpack
 * builds PHP apps on `dunglas/frankenphp:php<minor>-trixie`, a tag resolved
 * at build time (the registry mirror syncs a tag again on every pull), and
 * each image of a PHP minor line carries its newest PHP patch release and
 * the newest FrankenPHP. They stay out of the build's patch list (nothing
 * for launchroomd to change); the list on the deployment still counts them,
 * so the build key changes and the app is really built again. Pure.
 */
final class PatchRules
{
    /** Runtimes a build moves to a newer patch release, by ecosystem (launchroomd `state.PatchRuntimes`). */
    public const array RUNTIMES = SecurityPatch::RUNTIMES;

    /** Runtimes a rebuild alone updates (the FrankenPHP image of the app's PHP minor line), by ecosystem. */
    public const array REBUILDS = ['binary' => ['php', 'frankenphp']];

    public static function isRuntime(string $ecosystem, string $name): bool
    {
        return in_array($name, self::RUNTIMES[$ecosystem] ?? [], true);
    }

    public static function isRebuild(string $ecosystem, string $name): bool
    {
        return in_array($name, self::REBUILDS[$ecosystem] ?? [], true);
    }

    /**
     * Whether a fix must stay on the version's minor line: runtimes (a newer
     * minor brings new features) and PHP (the image tag names the minor).
     * FrankenPHP follows its major line: every image carries the newest one.
     */
    public static function minorLine(string $ecosystem, string $name): bool
    {
        return self::isRuntime($ecosystem, $name) || ($ecosystem === 'binary' && $name === 'php');
    }

    /**
     * The protocol patch, or null when a build can't apply it: another
     * ecosystem or runtime, a name or version outside the grammar, a fix
     * that isn't newer or is on another line.
     */
    public static function patch(string $ecosystem, string $name, string $version, string $fixed): ?SecurityPatch
    {
        $nameOk = match (true) {
            $ecosystem === 'npm' => preg_match(Grammar::NPM_PACKAGE, $name) === 1,
            $ecosystem === 'packagist' => preg_match(Grammar::COMPOSER_PACKAGE, $name) === 1,
            default => self::isRuntime($ecosystem, $name) || self::isRebuild($ecosystem, $name),
        };

        if (! $nameOk || ! self::isVersion($version) || ! self::isVersion($fixed) || self::compare($fixed, $version) <= 0) {
            return null;
        }

        if (self::line($version, self::minorLine($ecosystem, $name)) !== self::line($fixed, self::minorLine($ecosystem, $name))) {
            return null;
        }

        return new SecurityPatch($ecosystem, $name, $version, $fixed);
    }

    /** A release version a patch can name (protocol grammar `patchVersion`). */
    public static function isVersion(string $version): bool
    {
        return preg_match(Grammar::PATCH_VERSION, $version) === 1;
    }

    /**
     * The release line a patch stays in (launchroomd `PatchVersion.Line`):
     * the major (major.minor below 1.0) for packages, major.minor for
     * runtimes, whose minor releases bring new features.
     */
    public static function line(string $version, bool $runtime): ?string
    {
        if (preg_match('/^(?:v|go)?(\d+)\.(\d+)\./', $version, $m) !== 1) {
            return null;
        }

        return $runtime || $m[1] === '0' ? $m[1].'.'.$m[2] : $m[1];
    }

    public static function compare(string $a, string $b): int
    {
        return VersionOrder::compare(self::bare($a), self::bare($b)) ?? strcmp($a, $b);
    }

    private static function bare(string $version): string
    {
        return str_starts_with($version, 'go') ? substr($version, 2) : $version;
    }
}
