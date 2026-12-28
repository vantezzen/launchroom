<?php

declare(strict_types=1);

namespace App\Enums\Instance;

/**
 * The first-run checklist (docs/08 §3.1, U07), in the order of flows §1:
 * the server, then something running on its free address, then what can wait
 * (D181): your own domain, deploys on every push, backups with automatic
 * updates, and a channel for alerts. Stored skips (`instance_settings.onboarding.skipped`, and per team
 * in `teams[].skipped`) hold these values; the order is the case order.
 */
enum OnboardingStep: string
{
    case Server = 'server';
    case Project = 'project';
    case Domain = 'domain';
    case Github = 'github';
    case Backups = 'backups';
    case Alerts = 'alerts';

    public function skippable(): bool
    {
        return in_array($this, [self::Github, self::Domain, self::Backups, self::Alerts], true);
    }

    /**
     * Whether a scope shows the step: the platform domain is the instance's,
     * so a team owner's checklist leaves it out.
     */
    public function shownIn(OnboardingScope $scope): bool
    {
        return $scope === OnboardingScope::Instance || $this !== self::Domain;
    }

    /**
     * @return list<self>
     */
    public static function for(OnboardingScope $scope): array
    {
        return array_values(array_filter(self::cases(), static fn (self $step): bool => $step->shownIn($scope)));
    }

    /**
     * @return list<string>
     */
    public static function skippableValues(?OnboardingScope $scope = null): array
    {
        $steps = $scope instanceof OnboardingScope ? self::for($scope) : self::cases();

        return array_values(array_map(static fn (self $step): string => $step->value, array_filter($steps, static fn (self $step): bool => $step->skippable())));
    }
}
