<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Crons\StartCronRequestRun;
use App\Data\Api\CronRequestRunResource;
use App\Http\Api\ApiOperation;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Commands\CommandRun;
use App\Models\Environment;
use App\Models\Service;
use App\Models\User;
use App\Queries\CronRunHistory;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Run now of a cron that requests a path (D139) through the API: the
 * opt-in `run` ability and the same permission as one-off commands, over
 * the schedule settings' Run now.
 */
final class CronRequestRunController extends Controller
{
    use ScopesApiRoutes;

    #[ApiOperation(id: 'runCronRequest', summary: 'Run a cron that requests a path now', tag: 'Commands', response: CronRequestRunResource::class, status: 201, description: 'Requests the path on its app\'s private address from the live version, like a scheduled run. A cron that runs a command runs with POST …/command-runs {"scheduled": true} instead. Follow it with GET …/cron-request-runs/{task}.')]
    public function store(Request $request, Environment $environment, Service $service, #[CurrentUser] User $user, StartCronRequestRun $start, CronRunHistory $history): JsonResponse
    {
        $instance = RouteScope::editable(RouteScope::instanceIn($environment, $service));
        Gate::authorize('create', [CommandRun::class, $instance]);

        $task = $start->handle($instance, $user, $this->auditActor($request, $user));

        return ApiResponse::item(new CronRequestRunResource($task->public_id, $history->forTask($instance, $task->public_id)), 201);
    }

    #[ApiOperation(id: 'getCronRequestRun', summary: 'A request cron\'s Run now and its outcome', tag: 'Commands', response: CronRequestRunResource::class, description: '`run.running` is true until the server reported the answer: status code, duration and, for a failed one, the start of the answer.')]
    public function show(Environment $environment, Service $service, string $task, CronRunHistory $history): JsonResponse
    {
        $instance = RouteScope::instanceIn($environment, $service);
        Gate::authorize('viewAny', [CommandRun::class, $instance]);

        return ApiResponse::item(new CronRequestRunResource($task, $history->forTask($instance, $task) ?? abort(404)));
    }
}
