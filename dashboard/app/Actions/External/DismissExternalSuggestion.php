<?php

declare(strict_types=1);

namespace App\Actions\External;

use App\Models\Project;

/**
 * "Not now" on one outside service found in variables (D162): the
 * suggestion's id (preset and service ids, never values) joins the
 * project's dismissed list, so the canvas stops offering it until the
 * variables or services it names change. The newest 200 are kept.
 */
final readonly class DismissExternalSuggestion
{
    public function handle(Project $project, string $suggestionId): void
    {
        $settings = $project->settings;
        $dismissed = array_values(array_unique([...$settings->dismissedExternalSuggestions, substr($suggestionId, 0, 600)]));
        $settings->dismissedExternalSuggestions = array_slice($dismissed, -200);
        $project->forceFill(['settings' => $settings])->save();
    }
}
