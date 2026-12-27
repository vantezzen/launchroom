<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\CreateProject;
use App\Data\Attention\AttentionSummaryData;
use App\Data\Projects\CreateProjectData;
use App\Data\Projects\ServerReadinessData;
use App\Data\Projects\TeamWelcomeData;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Queries\ProjectSummaries;
use App\Queries\TeamAttention;
use App\Queries\TeamRecentDeployments;
use App\Queries\TeamServerReadiness;
use App\Queries\TeamWelcome;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The team's projects list, creating a project, and `/p/{project}`.
 */
final class ProjectController extends Controller
{
    /** Rows of "Recent deployments" on the projects page. */
    private const int RECENT_DEPLOYMENTS = 3;

    /**
     * The team's home (docs/08 §13): "Needs attention" (three rows and a count),
     * the team's last deployments, the project cards, whether the team has
     * a server and the one-time welcome for a new member.
     *
     * Everything comes in the first response: "Needs attention" and "Recent
     * deployments" sit above the cards, so loading them later moved the
     * cards under the pointer. Deferring also cost a second request that
     * built the project summaries again; the staged-changes diff in "Needs
     * you" is the one slow part (about 4 ms per environment).
     */
    public function index(#[CurrentUser] User $user, ProjectSummaries $summaries, TeamAttention $attention, TeamRecentDeployments $recent, TeamServerReadiness $readiness, TeamWelcome $welcome, #[CurrentTeam] Team $team): Response
    {
        Gate::authorize('viewAny', [Project::class, $team]);

        $projects = null;
        $load = static function () use (&$projects, $summaries, $team): array {
            return $projects ??= $summaries->for($team);
        };

        return Inertia::render('projects/index', [
            'projects' => $load,
            'attention' => static fn (): AttentionSummaryData => $attention->summary($team, $user, $load()),
            'recentDeployments' => static fn (): array => $recent->for($team, self::RECENT_DEPLOYMENTS),
            'canCreate' => Gate::allows('create', [Project::class, $team]),
            // "This team has no server yet" (U06) and the one-time welcome (U26).
            'serverReadiness' => static fn (): ServerReadinessData => $readiness->for($team, $user),
            'welcome' => static fn (): ?TeamWelcomeData => $welcome->for($team, $user, $load()),
        ]);
    }

    public function store(Request $request, CreateProjectData $data, #[CurrentUser] User $user, CreateProject $createProject, #[CurrentTeam] Team $team): RedirectResponse
    {
        Gate::authorize('create', [Project::class, $team]);

        $project = $createProject->handle($team, $data, $this->auditActor($request, $user));

        return to_route('projects.show', $project);
    }

    public function show(Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);

        $production = $project->production()->firstOrFail();

        return to_route('projects.canvas', [$project, $production]);
    }
}
