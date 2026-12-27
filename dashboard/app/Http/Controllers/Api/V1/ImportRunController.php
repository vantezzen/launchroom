<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Imports\AnswerImportQuestion;
use App\Actions\Imports\CancelImportRun;
use App\Actions\Imports\CheckImportDomain;
use App\Actions\Imports\CopyLatestData;
use App\Actions\Imports\CreateImportUpload;
use App\Actions\Imports\RetryDiscovery;
use App\Actions\Imports\RetryImportItem;
use App\Actions\Imports\SaveImportChoices;
use App\Actions\Imports\SkipImportItem;
use App\Actions\Imports\StartImportRun;
use App\Data\Api\Imports\ImportCutoverResource;
use App\Data\Api\Imports\ImportInventoryResource;
use App\Data\Api\Imports\ImportPlanResource;
use App\Data\Api\Imports\ImportRunResource;
use App\Data\Imports\Inputs\AnswerImportQuestionData;
use App\Data\Imports\Inputs\CopyLatestDataInput;
use App\Data\Imports\Inputs\SaveImportChoicesData;
use App\Data\Imports\Inputs\SkipImportItemData;
use App\Data\Imports\Pages\ImportRunSummaryData;
use App\Data\Transfers\Inputs\CreateTransferInput;
use App\Data\Transfers\TransferData;
use App\Http\Api\ApiOperation;
use App\Http\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\User;
use App\Queries\Api\ApiImports;
use App\Queries\Imports\ImportsIndexPage;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Imports from other platforms through the API (D134, docs/16 §2.2):
 * follow the reading, read the inventory and the plan, choose, answer,
 * start, follow the run, retry or skip rows, upload a dump, and the
 * cutover. The same Actions and policies as the dashboard's pages; a
 * pasted value is sealed into the run's vault and never echoed.
 */
final class ImportRunController extends Controller
{
    use ScopesApiRoutes;

    private const int LIMIT = 50;

    #[ApiOperation(id: 'listImportRuns', summary: 'Imports of the token\'s team, newest first', tag: 'Project imports', response: ImportRunSummaryData::class, list: true, description: 'The 50 newest.')]
    public function index(#[CurrentUser] User $user): JsonResponse
    {
        $team = $this->team($user);
        Gate::authorize('viewAny', [ImportRun::class, $team]);

        return ApiResponse::list(ImportRun::query()->where('team_id', $team->id)->latest('id')->limit(self::LIMIT)->get()
            ->map(static fn (ImportRun $run): ImportRunSummaryData => ImportsIndexPage::summary($run)));
    }

    #[ApiOperation(id: 'getImportRun', summary: 'An import: the reading, then the run with its rows and open questions', tag: 'Project imports', response: ImportRunResource::class, description: '`finished` says it ended. While it reads the source, `discovery` has the progress; once started, `projects` has one block per project with its rows and `questions` what the run waits on.')]
    public function show(ImportRun $importRun, #[CurrentUser] User $user, ApiImports $imports): JsonResponse
    {
        Gate::authorize('view', $importRun);

        return ApiResponse::item($imports->run($importRun, $user));
    }

    #[ApiOperation(id: 'getImportInventory', summary: 'What launchroom read at the source', tag: 'Project imports', response: ImportInventoryResource::class, description: 'Projects, environments, services and databases with variable keys and flags. Never a value. Available once the reading finished, until 7 days after the import ended.')]
    public function inventory(ImportRun $importRun, ApiImports $imports): JsonResponse
    {
        Gate::authorize('view', $importRun);

        return ApiResponse::item($imports->inventory($importRun));
    }

    #[ApiOperation(id: 'getImportPlan', summary: 'The plan for the current choices', tag: 'Project imports', response: ImportPlanResource::class, description: 'Computed again on every change while planning, frozen once started. `canStart` and `startBlocked` say whether POST …/start is accepted; `questions` are the open questions with their choices.')]
    public function plan(ImportRun $importRun, #[CurrentUser] User $user, ApiImports $imports): JsonResponse
    {
        Gate::authorize('view', $importRun);

        return ApiResponse::item($imports->plan($importRun, $user));
    }

    #[ApiOperation(id: 'saveImportChoices', summary: 'Choose what to import', tag: 'Project imports', response: ImportPlanResource::class, request: SaveImportChoicesData::class, description: 'Everything, or source projects by ref; items and environments to leave out; projects to import again; names for the planned projects. Answers the plan for the new choices.')]
    public function choices(ImportRun $importRun, SaveImportChoicesData $data, #[CurrentUser] User $user, SaveImportChoices $save, ApiImports $imports): JsonResponse
    {
        Gate::authorize('update', $importRun);
        $save->handle($importRun, $data);

        return ApiResponse::item($imports->plan($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'answerImportQuestion', summary: 'Answer an open question of an import', tag: 'Project imports', response: ImportPlanResource::class, request: AnswerImportQuestionData::class, description: 'One of the question\'s `choices`. A pasted value (`provide_value`) is sealed into the import\'s vault at once and never comes back; `text` names a project or sets a cron schedule; `serverId` and `repositoryId` pick a server or repository from the plan\'s lists. Works while planning and while the run waits.')]
    public function answer(ImportRun $importRun, AnswerImportQuestionData $data, #[CurrentUser] User $user, AnswerImportQuestion $answer, ApiImports $imports): JsonResponse
    {
        Gate::authorize('update', $importRun);
        $answer->handle($importRun, $data);

        return ApiResponse::item($imports->plan($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'startImportRun', summary: 'Start the import', tag: 'Project imports', response: ImportRunResource::class, description: 'Freezes the plan and creates the projects, copies, volumes and domains as rows. The apps at the source keep running until you switch domains.')]
    public function start(Request $request, ImportRun $importRun, #[CurrentUser] User $user, StartImportRun $start, ApiImports $imports): JsonResponse
    {
        Gate::authorize('update', $importRun);
        $start->handle($importRun, $user, $this->auditActor($request, $user));

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'retryImportDiscovery', summary: 'Read the source again after the reading stopped', tag: 'Project imports', response: ImportRunResource::class)]
    public function discover(ImportRun $importRun, #[CurrentUser] User $user, RetryDiscovery $retry, ApiImports $imports): JsonResponse
    {
        Gate::authorize('update', $importRun);
        $retry->handle($importRun);

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'cancelImportRun', summary: 'Cancel an import', tag: 'Project imports', response: ImportRunResource::class, description: 'Open rows stop; projects it created stay. The source token is deleted unless the source is kept.')]
    public function cancel(Request $request, ImportRun $importRun, #[CurrentUser] User $user, CancelImportRun $cancel, ApiImports $imports): JsonResponse
    {
        Gate::authorize('cancel', $importRun);
        $cancel->handle($importRun, $this->auditActor($request, $user));

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'retryImportItem', summary: 'Retry a failed row from the step that failed', tag: 'Project imports', response: ImportRunResource::class)]
    public function retry(ImportRun $importRun, ImportRunItem $importItem, #[CurrentUser] User $user, RetryImportItem $retry, ApiImports $imports): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $retry->handle($item);

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'skipImportItem', summary: 'Skip a row', tag: 'Project imports', response: ImportRunResource::class, request: SkipImportItemData::class, description: 'A database needs `confirmed: true`: its apps then start on an empty database.')]
    public function skip(Request $request, ImportRun $importRun, ImportRunItem $importItem, SkipImportItemData $data, #[CurrentUser] User $user, SkipImportItem $skip, ApiImports $imports): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $skip->handle($item, $data, $this->auditActor($request, $user));

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'createImportItemUpload', summary: 'Announce a dump upload for a database row', tag: 'Project imports', response: TransferData::class, request: CreateTransferInput::class, status: 201, description: 'Needs `data:transfer` too. Send the chunks and complete it with the transfer endpoints (PUT /transfers/{transfer}/chunks/{index}, POST /transfers/{transfer}/complete); the row copies the dump once it is complete.')]
    public function upload(ImportRun $importRun, ImportRunItem $importItem, CreateTransferInput $input, #[CurrentUser] User $user, CreateImportUpload $create): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);

        return ApiResponse::item(TransferData::fromTransfer($create->handle($item, $input, $user)), 201);
    }

    #[ApiOperation(id: 'copyLatestImportData', summary: 'Copy a database\'s latest data before the switch', tag: 'Project imports', response: ImportRunResource::class, request: CopyLatestDataInput::class, description: 'Stop the app at the source first and send `sourceStopped: true`. The launchroom apps that use the database stop until the copy is in.')]
    public function copyLatest(ImportRun $importRun, ImportRunItem $importItem, CopyLatestDataInput $data, #[CurrentUser] User $user, CopyLatestData $copy, ApiImports $imports): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $copy->handle($item);

        return ApiResponse::item($imports->run($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'checkImportDomain', summary: 'Check a domain row\'s DNS now', tag: 'Project imports', response: ImportCutoverResource::class)]
    public function check(ImportRun $importRun, ImportRunItem $importItem, #[CurrentUser] User $user, CheckImportDomain $check, ApiImports $imports): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('view', $item);
        $check->handle($item);

        return ApiResponse::item($imports->cutover($importRun->refresh(), $user));
    }

    #[ApiOperation(id: 'getImportCutover', summary: 'The switch: who serves each domain, and the databases to copy again', tag: 'Project imports', response: ImportCutoverResource::class, description: 'launchroom never changes DNS records; each domain lists the records to set and its latest check.')]
    public function cutover(ImportRun $importRun, #[CurrentUser] User $user, ApiImports $imports): JsonResponse
    {
        Gate::authorize('view', $importRun);

        return ApiResponse::item($imports->cutover($importRun, $user));
    }
}
