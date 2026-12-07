<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Imports\ConnectImportSource;
use App\Actions\Imports\ReconnectImportSource;
use App\Actions\Imports\RemoveImportSource;
use App\Actions\Imports\StartDiscovery;
use App\Actions\Imports\UpdateImportSource;
use App\Data\Api\Imports\ImportRunResource;
use App\Data\Imports\Inputs\ConnectImportSourceData;
use App\Data\Imports\Inputs\ReconnectImportSourceData;
use App\Data\Imports\Inputs\UpdateImportSourceData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Data\Imports\Pages\ImportSourceOptionData;
use App\Enums\Imports\ImportSourceKind;
use App\Http\Api\ApiOperation;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\User;
use App\Queries\Api\ApiImports;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SourceGuide;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Connected platforms through the API (D134, docs/16 §2.2): the same
 * Actions and policies as the dashboard's Connect step. A token is sealed
 * as soon as it is checked and never comes back in an answer.
 */
final class ImportSourceController extends Controller
{
    use ScopesApiRoutes;

    #[ApiOperation(id: 'listImportPlatforms', summary: 'Platforms launchroom imports from, with where to find each token', tag: 'Project imports', response: ImportSourceOptionData::class, list: true, description: '`available` says which have a reader in this version. The rest are listed so clients can say they come later.')]
    public function platforms(#[CurrentUser] User $user, SourceReaderRegistry $readers): JsonResponse
    {
        Gate::authorize('viewAny', [ImportSource::class, $this->team($user)]);
        $kinds = ImportSourceKind::cases();
        usort($kinds, static fn (ImportSourceKind $a, ImportSourceKind $b): int => (int) $readers->supports($b) <=> (int) $readers->supports($a));

        return ApiResponse::list(array_map(static fn (ImportSourceKind $kind): ImportSourceOptionData => SourceGuide::option($kind, $readers->supports($kind) && $kind->connectsWithToken()), $kinds));
    }

    #[ApiOperation(id: 'listImportSources', summary: 'Platforms kept connected for more imports', tag: 'Project imports', response: ImportSourceData::class, list: true)]
    public function index(#[CurrentUser] User $user): JsonResponse
    {
        $team = $this->team($user);
        Gate::authorize('viewAny', [ImportSource::class, $team]);

        return ApiResponse::list(ImportSource::query()->where('team_id', $team->id)->whereNotNull('token')->orderBy('label')->get()
            ->map(static fn (ImportSource $source): ImportSourceData => ImportSourceData::fromModel($source)));
    }

    #[ApiOperation(id: 'connectImportSource', summary: 'Connect a platform and start reading it', tag: 'Project imports', response: ImportRunResource::class, request: ConnectImportSourceData::class, status: 201, description: 'Checks the token with one read first: a wrong token, a missing scope or an unreachable panel is a validation error on that field (`scopes.<n>` per missing scope). Then the token is sealed and a new import starts reading; follow it with GET /import-runs/{run}. The token never comes back.')]
    public function store(Request $request, ConnectImportSourceData $data, #[CurrentUser] User $user, ConnectImportSource $connect, ApiImports $imports): JsonResponse
    {
        $team = $this->team($user);
        Gate::authorize('create', [ImportSource::class, $team]);
        Gate::authorize('create', [ImportRun::class, $team]);

        $run = $connect->handle($team, $data, $user, $this->auditActor($request, $user));

        return ApiResponse::item($imports->run($run->refresh(), $user), 201);
    }

    #[ApiOperation(id: 'updateImportSource', summary: 'Keep a platform connected after its import, or not', tag: 'Project imports', response: ImportSourceData::class, request: UpdateImportSourceData::class)]
    public function update(ImportSource $importSource, UpdateImportSourceData $data, UpdateImportSource $update): JsonResponse
    {
        Gate::authorize('update', $importSource);
        $update->handle($importSource, $data);

        return ApiResponse::item(ImportSourceData::fromModel($importSource->refresh()));
    }

    #[ApiOperation(id: 'reconnectImportSource', summary: 'Give a connected platform a new token', tag: 'Project imports', response: ImportSourceData::class, request: ReconnectImportSourceData::class, description: 'Checked like a new connection; a reading that stopped on the old token continues where it stopped.')]
    public function reconnect(Request $request, ImportSource $importSource, ReconnectImportSourceData $data, #[CurrentUser] User $user, ReconnectImportSource $reconnect): JsonResponse
    {
        Gate::authorize('update', $importSource);
        $reconnect->handle($importSource, $data, $this->auditActor($request, $user));

        return ApiResponse::item(ImportSourceData::fromModel($importSource->refresh()));
    }

    #[ApiOperation(id: 'deleteImportSource', summary: 'Disconnect a platform and delete its token', tag: 'Project imports', status: 204, description: 'Refused while launchroom reads it. Revoke the token at the platform too.')]
    public function destroy(Request $request, ImportSource $importSource, #[CurrentUser] User $user, RemoveImportSource $remove): Response
    {
        Gate::authorize('delete', $importSource);
        $remove->handle($importSource, $this->auditActor($request, $user));

        return ApiResponse::noContent();
    }

    #[ApiOperation(id: 'startImportFromSource', summary: 'Start another import from a kept platform', tag: 'Project imports', response: ImportRunResource::class, status: 201)]
    public function run(ImportSource $importSource, #[CurrentUser] User $user, StartDiscovery $start, ApiImports $imports): JsonResponse
    {
        Gate::authorize('update', $importSource);
        Gate::authorize('create', [ImportRun::class, $importSource->team]);

        return ApiResponse::item($imports->run($start->handle($importSource, $user)->refresh(), $user), 201);
    }
}
