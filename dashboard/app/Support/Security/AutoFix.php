<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Data\Protocol\V1\SecurityPatch;
use App\Enums\Security\AutoFixState;
use App\Enums\Security\SecurityPatchStatus;
use Carbon\CarbonImmutable;

/**
 * Will an automatic security fix handle this finding (D140, docs/22 §5.7)?
 * One predicate for both sides: the level rules (rule A9) and the build
 * side, which patches exactly what this says it expects to, so the page
 * never promises a fix nobody makes.
 *
 * launchroom patches at build time, so only images it builds with its own
 * build plan (not a repository's Dockerfile), with the service's switch on,
 * a fixed version in the same major line, a library the app runs or a
 * runtime launchroom installs (or a rebuild updates: PHP, FrankenPHP). A
 * recorded attempt decides after that:
 * pending covers it for PENDING_HOURS, deployed or failed don't (a deployed
 * patch whose version is still live didn't work). Without an attempt the
 * build side has EXPECT_MINUTES to start one. Pure.
 */
final class AutoFix
{
    /** Library ecosystems the build side can pin to a fixed version (owned with the build side). */
    public const array LIBRARY_ECOSYSTEMS = ['npm', 'packagist'];

    /**
     * Runtimes the build side installs in a chosen patch release (owned with
     * the build side, PatchRules): `binary` node, python and ruby, and Go's
     * stdlib.
     */
    public const array RUNTIMES = PatchRules::RUNTIMES;

    /**
     * Runtimes a rebuild updates (PatchRules::REBUILDS): PHP and FrankenPHP
     * come from the FrankenPHP image of the app's PHP minor line, resolved
     * at build time, which carries the line's newest PHP patch release.
     */
    public const array REBUILDS = PatchRules::REBUILDS;

    /** Minutes the build side has to start an expected patch. */
    public const int EXPECT_MINUTES = 60;

    /** Hours a patch may stay pending before the finding falls back to the urgency rules. */
    public const int PENDING_HOURS = 24;

    public static function coverage(AutoFixFacts $facts): AutoFixCoverage
    {
        $now = $facts->now ?? CarbonImmutable::now();
        $to = $facts->patchTo ?? $facts->fixedVersion;

        if ($facts->patch === SecurityPatchStatus::Pending) {
            return $facts->patchStartedAt instanceof CarbonImmutable && $facts->patchStartedAt->lessThan($now->subHours(self::PENDING_HOURS))
                ? new AutoFixCoverage(AutoFixState::Stalled, "The automatic update to {$to} hasn’t gone live in a day")
                : new AutoFixCoverage(AutoFixState::Pending, "launchroom is updating it to {$to} automatically");
        }

        if ($facts->patch === SecurityPatchStatus::Failed) {
            return new AutoFixCoverage(AutoFixState::Failed, "The automatic update to {$to} didn’t go live");
        }

        if ($facts->patch === SecurityPatchStatus::Deployed) {
            return new AutoFixCoverage(AutoFixState::Failed, "The automatic update went live, but {$facts->name} {$facts->version} is still there");
        }

        $gap = self::gap($facts);

        if ($gap !== null) {
            return new AutoFixCoverage(AutoFixState::None, $gap);
        }

        if ($facts->expectedSince instanceof CarbonImmutable && $facts->expectedSince->lessThan($now->subMinutes(self::EXPECT_MINUTES))) {
            return new AutoFixCoverage(AutoFixState::Stalled, "The automatic update to {$facts->fixedVersion} hasn’t started");
        }

        if (PatchRules::isRebuild($facts->ecosystem, $facts->name)) {
            return new AutoFixCoverage(AutoFixState::Expected, "Security updates will rebuild it on the newest image, which brings {$facts->fixedVersion} or newer");
        }

        return new AutoFixCoverage(AutoFixState::Expected, "Security updates will update it to {$facts->fixedVersion} automatically");
    }

    /**
     * Why nothing will patch it, or null when the build side will.
     */
    private static function gap(AutoFixFacts $facts): ?string
    {
        if (! $facts->builtImage) {
            return 'Comes with the image, so its maintainers ship the fix';
        }

        if ($facts->dockerfile) {
            return 'Built from your Dockerfile, which launchroom doesn’t change';
        }

        if ($facts->fixedVersion === null) {
            return 'No fixed version to update to yet';
        }

        $runtime = PatchRules::isRuntime($facts->ecosystem, $facts->name) || PatchRules::isRebuild($facts->ecosystem, $facts->name);

        if ($facts->isSystemLevel()) {
            if (! $runtime) {
                return 'Comes with the base image, so it needs a new build';
            }
        } elseif (! in_array($facts->ecosystem, self::LIBRARY_ECOSYSTEMS, true)) {
            return "launchroom can’t update {$facts->ecosystem} packages automatically yet";
        } elseif ($facts->scope !== 'runtime') {
            return 'launchroom only updates packages the app runs';
        }

        if (! $facts->enabled) {
            return 'Security updates are off for this service';
        }

        $from = self::line($facts->version);
        $to = self::line($facts->fixedVersion);

        if ($from === null || $to === null || $from !== $to) {
            return "The fix needs a major update ({$facts->version} to {$facts->fixedVersion})";
        }

        // Runtimes stay on their minor line (D140): a newer minor brings new features.
        if (PatchRules::minorLine($facts->ecosystem, $facts->name) && PatchRules::line($facts->version, true) !== PatchRules::line($facts->fixedVersion, true)) {
            return "The fix needs a minor update ({$facts->version} to {$facts->fixedVersion})";
        }

        if (! PatchRules::patch($facts->ecosystem, $facts->name, $facts->version, $facts->fixedVersion) instanceof SecurityPatch) {
            return "launchroom can’t read {$facts->version} as a release version";
        }

        return null;
    }

    /**
     * The release line updates stay in: the major version, or `0.minor`
     * before 1.0 (semver treats 0.x minors as breaking). Null when the
     * version doesn't start with a number.
     */
    public static function line(string $version): ?string
    {
        if (preg_match('/^(?:v|go)?(\d+)(?:\.(\d+))?/', $version, $m) !== 1) {
            return null;
        }

        return $m[1] === '0' ? '0.'.($m[2] ?? '0') : $m[1];
    }
}
