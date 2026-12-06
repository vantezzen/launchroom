<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Data\Security\FindingFixData;

/**
 * The one step that fixes a finding (docs/22 §9.3, D125), said in a
 * sentence, by where the package comes from:
 *
 * - an image launchroom didn't build: an image service pulls its tag again
 *   on Redeploy (docs/04 §8), so Redeploy brings the maintainers' fixed
 *   build; a database or worker image needs a newer image version;
 * - an app launchroom builds: a library is updated in the app's lockfile
 *   (with the command for its package manager), an operating system
 *   package or runtime comes with a newer base image on the next build.
 *
 * When an automatic security fix covers it (D140), the step says so.
 *
 * Redeploying the same commit of a built app reuses its image (build key,
 * docs/04 §7), so it is never offered as the fix for a built app. Pure;
 * the URLs are added by the caller.
 */
final class FindingFix
{
    public static function for(
        string $ecosystem,
        string $package,
        ?string $fixedVersion,
        bool $builtImage,
        string $serviceKind,
        string $service,
        ?string $lockfile,
        bool $resolved = false,
        bool $automatic = false,
    ): FindingFixData {
        if ($resolved) {
            return new FindingFixData('fixed', "Fixed: {$service} no longer runs this version of {$package}.");
        }

        // An automatic security fix covers it (D140, docs/22 §5.7).
        if ($automatic && $fixedVersion !== null) {
            return new FindingFixData('automatic', "launchroom is updating {$package} to {$fixedVersion} in {$service} for you. It shows under Fixed for you once it’s live.");
        }

        if ($fixedVersion === null) {
            return new FindingFixData('none', "No fixed version of {$package} yet. launchroom checks every day and shows the update here once there is one.");
        }

        $target = "{$package} {$fixedVersion}";

        if (! $builtImage) {
            return $serviceKind === 'image'
                ? new FindingFixData('redeploy', "Redeploy {$service} to pull its image again. Once the image’s maintainers ship {$target}, that brings the fix.")
                : new FindingFixData('new_image', "The fix comes with a newer {$service} image that includes {$target}. Change the image version in {$service}’s settings once one is out.");
        }

        if (in_array($ecosystem, ['deb', 'apk', 'rpm', 'binary'], true) || ($ecosystem === 'go' && $package === 'stdlib')) {
            return new FindingFixData('rebuild', "{$package} comes from the base image {$service} is built on. Deploy a new commit so it builds on a newer base image with {$target}.");
        }

        $where = $lockfile !== null ? basename($lockfile) : 'your dependencies';

        return new FindingFixData(
            'update_dependency',
            "Update {$package} to {$fixedVersion} or newer in {$where}, then push the change and deploy it.",
            self::command($ecosystem, $package, $fixedVersion, $lockfile),
        );
    }

    /** The package manager's update command, or null when there is no one-liner. */
    public static function command(string $ecosystem, string $package, string $fixed, ?string $lockfile): ?string
    {
        $file = $lockfile === null ? '' : strtolower(basename($lockfile));

        return match ($ecosystem) {
            'npm' => match (true) {
                str_starts_with($file, 'pnpm') => "pnpm add {$package}@{$fixed}",
                str_starts_with($file, 'yarn') => "yarn add {$package}@{$fixed}",
                str_starts_with($file, 'bun') => "bun add {$package}@{$fixed}",
                default => "npm install {$package}@{$fixed}",
            },
            'pypi' => match (true) {
                $file === 'poetry.lock' => "poetry add \"{$package}>={$fixed}\"",
                $file === 'uv.lock' => "uv add \"{$package}>={$fixed}\"",
                default => "pip install \"{$package}>={$fixed}\"",
            },
            'packagist' => "composer require \"{$package}:^{$fixed}\"",
            'rubygems' => "bundle update {$package}",
            'go' => "go get {$package}@".(str_starts_with($fixed, 'v') ? $fixed : "v{$fixed}"),
            'cargo' => "cargo update -p {$package} --precise {$fixed}",
            'nuget' => "dotnet add package {$package} --version {$fixed}",
            'hex' => "mix deps.update {$package}",
            'pub' => "dart pub upgrade {$package}",
            default => null,
        };
    }
}
