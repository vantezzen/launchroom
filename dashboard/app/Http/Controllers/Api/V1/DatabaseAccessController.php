<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\RemoteAccess\EndRemoteAccess;
use App\Actions\RemoteAccess\OpenRemoteAccess;
use App\Data\Api\DatabaseAccessResource;
use App\Data\Api\OpenDatabaseAccessInput;
use App\Data\RemoteAccess\OpenRemoteAccessData;
use App\Enums\RemoteAccess\RemoteAccessKind;
use App\Exceptions\DomainRuleViolation;
use App\Http\Api\ApiOperation;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\Service;
use App\Models\User;
use App\Queries\RemoteAccess\RemoteAccessView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Temporary access to a database outside production for `launchroom run`
 * (D182, docs/09 R39).
 */
final class DatabaseAccessController extends Controller
{
    use ScopesApiRoutes;

    #[ApiOperation(id: 'openDatabaseAccess', summary: 'Open a database outside production for your address', tag: 'Data', response: DatabaseAccessResource::class, request: OpenDatabaseAccessInput::class, status: 201, description: 'PostgreSQL, Redis and Valkey. Needs a personal token and Data access. The port answers to the address of this request only, over TLS. Read the access until `port` is set, and delete it when you are done. Revoking the token closes it.')]
    public function store(Request $request, Environment $environment, Service $service, OpenDatabaseAccessInput $input, #[CurrentUser] User $user, OpenRemoteAccess $open): JsonResponse
    {
        $instance = RouteScope::instanceIn($environment, $service);
        Gate::authorize('view', $instance);
        $decision = Gate::inspect('connect', [RemoteAccess::class, $instance]);

        if ($decision->denied()) {
            throw DomainRuleViolation::forbidden($decision->message() ?? 'This token can’t open databases.');
        }

        $access = $open->handle($user, $instance, RemoteAccessKind::Database, new OpenRemoteAccessData(
            allowFrom: array_filter([$request->ip()]),
            durationMinutes: $input->durationMinutes,
            allowWrites: $input->allowWrites,
        ), $this->auditActor($request, $user), $this->token($user));

        return ApiResponse::item(RemoteAccessView::resource($access), 201)->header('Cache-Control', 'no-store, private');
    }

    #[ApiOperation(id: 'getDatabaseAccess', summary: 'A database access this token opened', tag: 'Data', response: DatabaseAccessResource::class)]
    public function show(RemoteAccess $remoteAccess): JsonResponse
    {
        Gate::authorize('useWithToken', $remoteAccess);

        return ApiResponse::item(RemoteAccessView::resource($remoteAccess))->header('Cache-Control', 'no-store, private');
    }

    #[ApiOperation(id: 'endDatabaseAccess', summary: 'End a database access this token opened', tag: 'Data', status: 204)]
    public function destroy(RemoteAccess $remoteAccess, #[CurrentUser] User $user, EndRemoteAccess $end): Response
    {
        Gate::authorize('useWithToken', $remoteAccess);
        $end->handle($remoteAccess, $user);

        return response()->noContent();
    }
}
