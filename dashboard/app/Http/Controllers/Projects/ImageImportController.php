<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Projects\ImportImage;
use App\Data\Projects\ImportImageData;
use App\Enums\DeploymentTrigger;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\UnresolvedReferences;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Projects\ImageInspector;
use App\Support\Images\ImageReference;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Deploy an image" on New project (U04): read an image's registry for its
 * ports before anything exists, then create the project with one image
 * service and deploy it, like importing a repository.
 */
final class ImageImportController extends Controller
{
    /**
     * `GET /projects/-/image?image=nginx:alpine`: whether the image exists
     * and the port it declares. Nothing is stored. `project` (the Add sheet
     * of a canvas) asks with that project's team, whose registry sign-ins
     * deploying uses, and needs the right to add services to it.
     */
    public function inspect(Request $request, ImageInspector $inspector, #[CurrentTeam] Team $team, #[CurrentUser] User $user): JsonResponse
    {
        if ($request->has('project')) {
            $project = Project::query()
                ->whereIn('team_id', $user->teams()->select('teams.id'))
                ->where('public_id', $request->string('project')->value())
                ->firstOrFail();
            Gate::authorize('create', [Service::class, $project]);
            $team = $project->team;
        } else {
            Gate::authorize('create', [Project::class, $team]);
        }

        $typed = trim((string) $request->query('image', ''));
        $reference = ImageReference::tryParse($typed);

        if (! $reference instanceof ImageReference) {
            return new JsonResponse(['message' => 'That isn’t an image name launchroom can read, for example nginx:alpine or ghcr.io/owner/app:1.2.'], 422);
        }

        return new JsonResponse($inspector->inspect($team->id, $reference, $typed))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, ImportImageData $data, #[CurrentUser] User $user, ImportImage $import, DeployEnvironment $deploy, #[CurrentTeam] Team $team): RedirectResponse
    {
        Gate::authorize('create', [Project::class, $team]);

        $actor = $this->auditActor($request, $user);
        $project = $import->handle($team, $data, $user, $actor);
        $production = $project->production()->sole();

        if (! $data->deploy) {
            Toast::success("{$project->name} is ready. Set its variables, then deploy.");
        } elseif (Gate::allows('deploy', $production)) {
            try {
                $deploy->handle($production, $user, $actor, 'Deployed the image '.trim($data->image), DeploymentTrigger::Config);
                Toast::success("{$project->name} is deploying.");
            } catch (DomainRuleViolation|UnresolvedReferences $e) {
                Toast::warning("{$project->name} is ready but didn’t deploy: {$e->getMessage()}");
            }
        }

        return to_route('projects.canvas', [$project, $production]);
    }
}
