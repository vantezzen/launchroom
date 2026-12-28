<?php

declare(strict_types=1);

namespace App\Http\Controllers\Activity;

use App\Data\Activity\ActivityFiltersData;
use App\Data\Activity\ActivityPersonData;
use App\Data\Canvas\ProjectLinkData;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Queries\TeamActivity;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * `/activity`: the team-wide activity feed in the sidebar (direction §3.1,
 * §5.4): deploys, rollbacks, promotions and changes across the current
 * team's projects, filterable by project, person and kind, with the alerts still
 * firing pinned on top (U41).
 */
final class TeamActivityController extends Controller
{
    public function __invoke(Request $request, #[CurrentUser] User $user, TeamActivity $activity, #[CurrentTeam] Team $team): Response
    {
        Gate::authorize('viewAny', [Project::class, $team]);
        $filters = ActivityFiltersData::validateAndCreate($request->query());

        $projects = Project::query()
            ->where('team_id', $team->id)
            ->orderBy('name')
            ->get(['id', 'public_id', 'name']);

        // A project of another team in the query reads as no project at all.
        if ($filters->project !== null && $projects->doesntContain('public_id', $filters->project)) {
            $filters->project = null;
        }

        $people = TeamActivity::people($team->id);

        // Nor does someone who isn't a member of this team.
        if ($filters->person !== null && ! array_any($people, static fn (ActivityPersonData $person): bool => $person->id === $filters->person)) {
            $filters->person = null;
        }

        $entries = $activity->get($team->id, $filters);

        return Inertia::render('activity', [
            'projects' => $projects
                ->map(static fn (Project $project): ProjectLinkData => new ProjectLinkData($project->public_id, $project->name))
                ->values()
                ->all(),
            'people' => $people,
            'entries' => array_slice($entries, 0, $filters->limit),
            'hasMore' => count($entries) > $filters->limit,
            'openAlerts' => $activity->openAlerts($team->id, $projects->firstWhere('public_id', $filters->project)?->id),
            'filters' => ['project' => $filters->project, 'person' => $filters->person, 'kind' => $filters->kind, 'state' => $filters->state, 'limit' => $filters->limit],
            // "Audit log verified ✓ up to <time>" (docs/09 R34): instance-wide, no details.
            'auditVerification' => $user->is_instance_owner === true
                ? InstanceSettings::current()->audit_verification
                : InstanceSettings::current()->audit_verification?->withoutDetails(),
        ]);
    }
}
