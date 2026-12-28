<?php

declare(strict_types=1);

namespace App\Actions\Instance;

use App\Data\Instance\OnboardingStateData;
use App\Data\Instance\TeamOnboardingStateData;
use App\Enums\Instance\OnboardingScope;
use App\Enums\Instance\OnboardingStep;
use App\Models\InstanceSettings;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Skips or un-skips a first-run step, or dismisses / reopens the checklist
 * (docs/08 §3.1): the instance owner's ($team null) or a team owner's
 * (U06, stored in the team's entry). Steps that are done stay done
 * regardless; a step the scope doesn't show can't be skipped.
 */
final class UpdateOnboarding
{
    public function handle(?Team $team, ?bool $dismissed, ?string $skip, ?string $unskip, ?bool $manualUpdates = null): InstanceSettings
    {
        return DB::transaction(static function () use ($team, $dismissed, $skip, $unskip, $manualUpdates): InstanceSettings {
            $settings = InstanceSettings::lockedForUpdate();
            $onboarding = clone ($settings->onboarding ?? new OnboardingStateData);
            $scope = $team instanceof Team ? OnboardingScope::Team : OnboardingScope::Instance;
            $state = $team instanceof Team ? clone $onboarding->forTeam($team->id) : null;
            $allowed = OnboardingStep::skippableValues($scope);
            $skipped = array_values(array_intersect($state->skipped ?? $onboarding->skipped, $allowed));

            if ($skip !== null && in_array($skip, $allowed, true) && ! in_array($skip, $skipped, true)) {
                $skipped[] = $skip;
            }

            if ($unskip !== null) {
                $skipped = array_values(array_diff($skipped, [$unskip]));
            }

            $dismissedAt = match ($dismissed) {
                true => now()->toIso8601ZuluString(),
                false => null,
                null => $state instanceof TeamOnboardingStateData ? $state->dismissedAt : $onboarding->dismissedAt,
            };

            if ($state instanceof TeamOnboardingStateData) {
                $state->skipped = $skipped;
                $state->dismissedAt = $dismissedAt;
                $onboarding = $onboarding->withTeam($state);
            } else {
                $onboarding->skipped = $skipped;
                $onboarding->dismissedAt = $dismissedAt;
                $onboarding->manualUpdates = $manualUpdates ?? $onboarding->manualUpdates;
            }

            $settings->forceFill(['onboarding' => $onboarding])->save();

            return $settings;
        });
    }
}
