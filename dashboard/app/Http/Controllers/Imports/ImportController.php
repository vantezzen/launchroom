<?php

declare(strict_types=1);

namespace App\Http\Controllers\Imports;

use App\Enums\Imports\ImportPlanStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Imports\ImportRun;
use App\Models\Team;
use App\Models\User;
use App\Queries\Imports\ImportCutoverPage;
use App\Queries\Imports\ImportDiscoverPage;
use App\Queries\Imports\ImportNewPage;
use App\Queries\Imports\ImportPlanPage;
use App\Queries\Imports\ImportRunPage;
use App\Queries\Imports\ImportsIndexPage;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The import pages (docs/25 §6.3): the list, Source and Connect, then one
 * address per import whose page follows its status (reading, Choose and
 * Review, the run and its done summary), and the cutover.
 */
final class ImportController extends Controller
{
    public function index(#[CurrentTeam] Team $team, ImportsIndexPage $page): Response
    {
        Gate::authorize('viewAny', [ImportRun::class, $team]);

        return Inertia::render('imports/index', $page->for($team));
    }

    public function create(Request $request, #[CurrentTeam] Team $team, #[CurrentUser] User $user, ImportNewPage $page): Response
    {
        Gate::authorize('create', [ImportRun::class, $team]);
        $source = $request->query('source');

        return Inertia::render('imports/new', $page->for($team, $user, is_string($source) ? ImportSourceKind::tryFrom($source) : null));
    }

    public function show(Request $request, ImportRun $importRun, #[CurrentUser] User $user, ImportDiscoverPage $discover, ImportPlanPage $plan, ImportRunPage $run): Response
    {
        Gate::authorize('view', $importRun);
        $step = $request->query('step');

        return match ($importRun->status) {
            ImportRunStatus::Discovering => Inertia::render('imports/discover', $discover->for($importRun, $user)),
            ImportRunStatus::Planning => Inertia::render('imports/plan', $plan->for($importRun, $user, (is_string($step) ? ImportPlanStep::tryFrom($step) : null) ?? ImportPlanStep::Choose)),
            default => Inertia::render('imports/run', $run->for($importRun, $user)),
        };
    }

    public function cutover(ImportRun $importRun, #[CurrentUser] User $user, ImportCutoverPage $page): Response
    {
        Gate::authorize('view', $importRun);

        return Inertia::render('imports/cutover', $page->for($importRun, $user));
    }
}
