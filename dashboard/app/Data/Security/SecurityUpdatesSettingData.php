<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * Settings → Build → Security updates of an app (D140): the switch, and
 * whether the app builds with its own Dockerfile (launchroom doesn't change
 * those, so the switch has nothing to do).
 */
final class SecurityUpdatesSettingData extends Data
{
    public function __construct(
        public bool $enabled,
        public bool $dockerfile,
        /** Patches the live build applied. */
        public int $applied,
    ) {}
}
