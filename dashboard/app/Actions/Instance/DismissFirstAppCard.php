<?php

declare(strict_types=1);

namespace App\Actions\Instance;

use App\Data\Instance\OnboardingStateData;
use App\Models\InstanceSettings;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Closes the first-live card on the canvas for good (docs/08 §3.1): the
 * moment is shown once per instance, or once per team for a team owner's
 * checklist (U06). Stored next to the checklist's other UI state.
 */
final class DismissFirstAppCard
{
    public function handle(?Team $team = null): void
    {
        DB::transaction(static function () use ($team): void {
            $settings = InstanceSettings::lockedForUpdate();
            $onboarding = clone ($settings->onboarding ?? new OnboardingStateData);

            if ($team instanceof Team) {
                $state = clone $onboarding->forTeam($team->id);
                $state->firstAppSeenAt ??= now()->toIso8601ZuluString();
                $onboarding = $onboarding->withTeam($state);
            } else {
                $onboarding->firstAppSeenAt ??= now()->toIso8601ZuluString();
            }

            $settings->forceFill(['onboarding' => $onboarding])->save();
        });
    }
}
