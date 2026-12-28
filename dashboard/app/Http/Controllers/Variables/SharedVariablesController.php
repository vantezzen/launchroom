<?php

declare(strict_types=1);

namespace App\Http\Controllers\Variables;

use App\Actions\Variables\CreateVariable;
use App\Data\Variables\VariableInput;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use App\Models\Variable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A variable of the project instead of one service (docs/06 §3.1). Services
 * switch it on ({@see SharedVariableUsageController}) or reference it as
 * `${{shared.KEY}}`. Editing and removing use the routes every variable has.
 */
final class SharedVariablesController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, VariableInput $input, #[CurrentUser] User $user, CreateVariable $create): JsonResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('create', [Variable::class, $project]);

        $variable = $create->handle($project, null, $input, $user, $this->auditActor($request, $user));

        return response()->json(['id' => $variable->public_id], 201);
    }
}
