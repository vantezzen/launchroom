<?php

declare(strict_types=1);

namespace App\Data\Instance;

use Spatie\LaravelData\Data;

/**
 * `instance_settings.onboarding`: the first-run checklist's stored choices
 * (docs/08 §3.1). The steps' state itself is derived (OnboardingChecklist).
 */
final class OnboardingStateData extends Data
{
    /**
     * @param  list<string>  $skipped  skipped App\Enums\Instance\OnboardingStep values
     * @param  list<int>  $twoFactorDismissed  users who chose "Not now" on the 2FA recommendation
     * @param  list<int>  $smallServerHintDismissed  users who dismissed "This server is small"
     * @param  list<TeamOnboardingStateData>  $teams  team owners' checklists (U06), one entry per team
     */
    public function __construct(
        public ?string $dismissedAt = null,
        public array $skipped = [],
        public array $twoFactorDismissed = [],
        public array $smallServerHintDismissed = [],
        /** The platform domain the owner continued with and whether its DNS check passed then. */
        public ?DomainConfirmationData $domainConfirmed = null,
        /** The first-live card on the canvas was dismissed (ISO 8601). */
        public ?string $firstAppSeenAt = null,
        public array $teams = [],
        /** The owner went on without automatic updates (D181): the backups step doesn't wait for them. */
        public bool $manualUpdates = false,
    ) {}

    public function forTeam(int $teamId): TeamOnboardingStateData
    {
        foreach ($this->teams as $team) {
            if ($team->teamId === $teamId) {
                return $team;
            }
        }

        return new TeamOnboardingStateData($teamId);
    }

    /**
     * A copy with $state replacing the team's entry.
     */
    public function withTeam(TeamOnboardingStateData $state): self
    {
        $copy = clone $this;
        $copy->teams = [
            ...array_values(array_filter($this->teams, static fn (TeamOnboardingStateData $team): bool => $team->teamId !== $state->teamId)),
            $state,
        ];

        return $copy;
    }

    public function confirmed(?string $domain): bool
    {
        return $domain !== null && $domain !== '' && $this->domainConfirmed?->domain === $domain;
    }

    /**
     * Whether $domain's DNS check passed when the owner continued with it
     * (null: not confirmed, or confirmed before the check existed).
     */
    public function verified(?string $domain): ?bool
    {
        return $this->confirmed($domain) ? $this->domainConfirmed?->verified : null;
    }
}
