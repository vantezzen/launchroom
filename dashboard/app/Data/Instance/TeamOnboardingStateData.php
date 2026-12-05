<?php

declare(strict_types=1);

namespace App\Data\Instance;

use Spatie\LaravelData\Data;

/**
 * A team owner's Get started choices (U06), kept in
 * `instance_settings.onboarding.teams`: what they skipped, whether they hid
 * it and whether the first-live card was closed. The steps are derived.
 */
final class TeamOnboardingStateData extends Data
{
    /**
     * @param  list<string>  $skipped  skipped App\Enums\Instance\OnboardingStep values
     */
    public function __construct(
        public int $teamId,
        public array $skipped = [],
        public ?string $dismissedAt = null,
        public ?string $firstAppSeenAt = null,
    ) {}
}
