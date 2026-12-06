<?php

declare(strict_types=1);

namespace App\Http\Controllers\Crons;

use App\Actions\Crons\StartCronRequestRun;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Commands\CommandRun;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Queries\CronRunHistory;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Run now of a request-path cron (D139): start it, then follow that run
 * until it ends. JSON for the schedule settings' card. The same
 * permission as one-off commands (D131).
 */
final class CronRequestRunController extends Controller
{
    public function store(Request $request, Project $project, Environment $environment, Service $service, #[CurrentUser] User $user, StartCronRequestRun $start, CronRunHistory $history): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('view', $instance);
        Gate::authorize('create', [CommandRun::class, $instance]);

        $task = $start->handle($instance, $user, $this->auditActor($request, $user));

        return $this->json(['task' => $task->public_id, 'run' => $history->forTask($instance, $task->public_id)], 201);
    }

    public function show(Project $project, Environment $environment, Service $service, string $task, CronRunHistory $history): JsonResponse
    {
        $instance = RouteScope::instance($project, $environment, $service);
        Gate::authorize('view', $instance);

        return $this->json(['task' => $task, 'run' => $history->forTask($instance, $task) ?? abort(404)]);
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
