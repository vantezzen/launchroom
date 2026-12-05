<?php

declare(strict_types=1);

namespace App\Data\Services;

use Spatie\LaravelData\Data;

/**
 * An in-memory folder of a service (D130): launchroomd mounts a tmpfs of
 * `sizeMb` at `target` (mode 1777, nosuid, nodev). It lives in memory, so it
 * counts against the memory limit. Rules: App\Support\Services\RuntimeOptionRules.
 */
final class TmpfsMount extends Data
{
    public function __construct(
        public string $target,
        public int $sizeMb,
    ) {}
}
