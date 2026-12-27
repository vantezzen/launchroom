<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\ImportPlan;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedService;
use App\Enums\Imports\NeedsYouWait;
use App\Enums\Imports\PlannedServiceStatus;

/**
 * Why an import can't start yet (docs/25 §6), one sentence for the Start
 * button and the refusal: nothing chosen, or questions that hold back the
 * start still open.
 */
final class StartRules
{
    public static function blocked(ImportPlan $plan): ?string
    {
        if ($plan->projects === []) {
            return array_any($plan->services, static fn (PlannedService $service): bool => $service->status === PlannedServiceStatus::AlreadyImported)
                ? 'Everything here was imported before.'
                : 'Choose at least one project to import.';
        }

        $open = $plan->open(NeedsYouWait::Start);

        if ($open === []) {
            return null;
        }

        $titles = implode(', ', array_map(static fn (NeedsYouQuestion $question): string => $question->title, array_slice($open, 0, 3)));

        return 'Answer the open questions first: '.$titles.(count($open) > 3 ? ' and '.(count($open) - 3).' more.' : '.');
    }
}
