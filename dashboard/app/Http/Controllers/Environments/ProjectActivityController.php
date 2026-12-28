<?php

declare(strict_types=1);

namespace App\Http\Controllers\Environments;

use App\Data\Activity\ActivityFiltersData;
use App\Data\Activity\ActivityPersonData;
use App\Data\Activity\ProjectActivityFilterData;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Queries\ProjectShell;
use App\Queries\TeamActivity;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * `/p/{project}/activity`: the activity feed filtered to one project
 * (deploys, rollbacks, promotions, environment copies, services added),
 * newest first, grouped by day on the page.
 */
final class ProjectActivityController extends Controller
{
    public function __invoke(Project $project, ProjectActivityFilterData $data, TeamActivity $activity): Response
    {
        Gate::authorize('view', $project);
        $filters = new ActivityFiltersData($project->public_id, $data->kind, $data->person, $data->state, $data->limit);
        $people = TeamActivity::people($project->team_id);

        // Someone who isn't a member of this team reads as nobody.
        if ($filters->person !== null && ! array_any($people, static fn (ActivityPersonData $person): bool => $person->id === $filters->person)) {
            $filters->person = null;
        }

        $entries = $activity->get($project->team_id, $filters);

        return Inertia::render('projects/activity', [
            ...ProjectShell::props($project, null),
            'people' => $people,
            'entries' => array_slice($entries, 0, $filters->limit),
            'hasMore' => count($entries) > $filters->limit,
            'openAlerts' => $activity->openAlerts($project->team_id, $project->id),
            'filters' => ['project' => $project->public_id, 'person' => $filters->person, 'kind' => $filters->kind, 'state' => $filters->state, 'limit' => $filters->limit],
        ]);
    }
}
