<?php

declare(strict_types=1);

namespace App\Enums\Security;

/**
 * Why a build didn't apply a security patch (D140, protocol
 * PatchSkipReason). The label finishes "Not updated: …" on the deployment
 * page and in the security center.
 */
enum PatchSkipReason: string
{
    case Dockerfile = 'dockerfile';
    case NotFound = 'not_found';
    case AlreadyFixed = 'already_fixed';
    case NoLockfile = 'no_lockfile';
    case Unsupported = 'unsupported';
    case OwnOverride = 'own_override';
    case OwnInstallCommand = 'own_install_command';
    case SeveralLines = 'several_lines';
    case ResolutionFailed = 'resolution_failed';
    case InstallFailed = 'install_failed';
    case NotVerified = 'not_verified';
    case NoRelease = 'no_release';
    case SetInLaunchroom = 'set_in_launchroom';

    public function label(): string
    {
        return match ($this) {
            self::Dockerfile => 'the service builds with its own Dockerfile, which launchroom doesn’t change',
            self::NotFound => 'this build doesn’t contain that version',
            self::AlreadyFixed => 'the lockfile already asks for a fixed version',
            self::NoLockfile => 'there is no lockfile to update',
            self::Unsupported => 'launchroom can’t update this lockfile or package manager yet',
            self::OwnOverride => 'the project already overrides this package itself',
            self::OwnInstallCommand => 'the service sets its own install command',
            self::SeveralLines => 'yarn 1 can’t update one major version of a package that is installed in several',
            self::ResolutionFailed => 'the package manager couldn’t move to the fixed version (version constraints or conflicts)',
            self::InstallFailed => 'the install failed with the fixed version, so the build installed the old one',
            self::NotVerified => 'after the install, the lockfile still had an affected version',
            self::NoRelease => 'no release of that line with the fix is available yet',
            self::SetInLaunchroom => 'the version is set in the service’s build settings',
        };
    }

    /**
     * Reasons that say the patch isn't needed (anymore): nothing failed.
     */
    public function isMoot(): bool
    {
        return $this === self::AlreadyFixed || $this === self::NotFound;
    }
}
