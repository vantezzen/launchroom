<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Enums\Security\SecurityPatchStatus;
use Carbon\CarbonImmutable;

/**
 * The inputs of AutoFix for one finding (D140, docs/22 §5.7): where the
 * package comes from, the service's switch and the latest recorded attempt.
 */
final readonly class AutoFixFacts
{
    public function __construct(
        /** The service's "Security updates" switch (`service_instances.security_updates`). */
        public bool $enabled,
        /** The image was built by launchroom (else pulled from a registry). */
        public bool $builtImage,
        /** The live deployment was built from the repository's own Dockerfile. */
        public bool $dockerfile,
        public string $ecosystem,
        public string $name,
        /** `runtime`, `dev`, `client` or `unknown`. */
        public string $scope,
        public string $version,
        public ?string $fixedVersion,
        /** The latest attempt for this instance, package and version; null without one. */
        public ?SecurityPatchStatus $patch = null,
        public ?CarbonImmutable $patchStartedAt = null,
        public ?string $patchTo = null,
        /** Since when launchroom has expected to patch it without an attempt (the finding's "Fixing" since). */
        public ?CarbonImmutable $expectedSince = null,
        public ?CarbonImmutable $now = null,
    ) {}

    /**
     * OS packages and runtime binaries (docs/22 §5.3).
     */
    public function isSystemLevel(): bool
    {
        return in_array($this->ecosystem, ['deb', 'apk', 'rpm', 'binary'], true)
            || ($this->ecosystem === 'go' && $this->name === 'stdlib');
    }
}
