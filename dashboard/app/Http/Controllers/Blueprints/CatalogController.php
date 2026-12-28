<?php

declare(strict_types=1);

namespace App\Http\Controllers\Blueprints;

use App\Actions\Blueprints\AddTemplateToEnvironment;
use App\Data\Templates\UseTemplateData;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Connection;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\Templates\TeamTemplate;
use App\Models\User;
use App\Models\Variable;
use App\Services\Templates\TemplateCatalog;
use App\Support\StartHint;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDefinition;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Add from catalog" on a canvas (docs/17 §4): the catalog as JSON for
 * the add sheet, and adding a template's services to this environment
 * (staged, docs/06 §4).
 */
final class CatalogController extends Controller
{
    public function index(Project $project, Environment $environment, TemplateCatalog $catalog): JsonResponse
    {
        Gate::authorize('create', [Service::class, $project]);
        RouteScope::environment($project, $environment);

        // launchroom's templates, then the team's own (D136).
        return new JsonResponse(['templates' => $catalog->summariesFor($project->team), 'categories' => TemplateCompiler::CATEGORIES]);
    }

    public function store(Request $request, Project $project, Environment $environment, string $template, UseTemplateData $data, #[CurrentUser] User $user, TemplateCatalog $catalog, AddTemplateToEnvironment $add): RedirectResponse
    {
        Gate::authorize('create', [Service::class, $project]);
        Gate::authorize('create', [Connection::class, $project]);
        Gate::authorize('create', [Variable::class, $project]);
        RouteScope::environment($project, $environment);
        $definition = $catalog->template($template);
        abort_if(! $definition instanceof TemplateDefinition, 404);

        return $this->add($request, $project, $environment, $definition, $data, $user, $add);
    }

    /**
     * One of the team's own templates (D136) added to this environment.
     */
    public function storeFromTeam(Request $request, Project $project, Environment $environment, TeamTemplate $teamTemplate, UseTemplateData $data, #[CurrentUser] User $user, TemplateCatalog $catalog, AddTemplateToEnvironment $add): RedirectResponse
    {
        Gate::authorize('create', [Service::class, $project]);
        Gate::authorize('create', [Connection::class, $project]);
        Gate::authorize('create', [Variable::class, $project]);
        RouteScope::environment($project, $environment);
        abort_unless($teamTemplate->team_id === $project->team_id, 404);
        Gate::authorize('view', $teamTemplate);
        $definition = $catalog->teamTemplate($teamTemplate);

        if (! $definition instanceof TemplateDefinition) {
            Toast::error("{$teamTemplate->name} doesn’t pass launchroom’s checks any more.");

            return back();
        }

        return $this->add($request, $project, $environment, $definition, $data, $user, $add);
    }

    private function add(Request $request, Project $project, Environment $environment, TemplateDefinition $definition, UseTemplateData $data, User $user, AddTemplateToEnvironment $add): RedirectResponse
    {
        $services = $add->handle($project, $environment, $definition, $data, $user, $this->auditActor($request, $user));

        Toast::success("{$definition->name} added (".count($services).' '.(count($services) === 1 ? 'service' : 'services').'). '.StartHint::for($environment));

        return to_route('projects.canvas', [$project, $environment]);
    }
}
