<?php

declare(strict_types=1);

namespace App\Http\Controllers\Imports;

use App\Actions\Imports\CheckImportDomain;
use App\Actions\Imports\CopyLatestData;
use App\Actions\Imports\CreateImportUpload;
use App\Actions\Imports\RetryImportItem;
use App\Actions\Imports\SkipImportItem;
use App\Data\Imports\Inputs\CopyLatestDataInput;
use App\Data\Imports\Inputs\SkipImportItemData;
use App\Data\Transfers\Inputs\CreateTransferInput;
use App\Data\Transfers\TransferData;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * One row of an import run (docs/25 §6): retry it from the step that
 * failed, skip it, upload a dump for a database, copy a database's data
 * again before the switch, or check a domain's DNS now.
 */
final class ImportItemController extends Controller
{
    public function retry(ImportRun $importRun, ImportRunItem $importItem, RetryImportItem $retry): RedirectResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $retry->handle($item);

        return back();
    }

    public function skip(Request $request, ImportRun $importRun, ImportRunItem $importItem, SkipImportItemData $data, #[CurrentUser] User $user, SkipImportItem $skip): RedirectResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $skip->handle($item, $data, $this->auditActor($request, $user));

        return back();
    }

    /**
     * Announces the upload of a dump for a database item; the chunks and
     * the completion go through the ordinary transfer routes.
     */
    public function upload(ImportRun $importRun, ImportRunItem $importItem, CreateTransferInput $input, #[CurrentUser] User $user, CreateImportUpload $create): JsonResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);

        return response()->json(TransferData::fromTransfer($create->handle($item, $input, $user)), 201);
    }

    public function copyLatest(ImportRun $importRun, ImportRunItem $importItem, CopyLatestDataInput $data, CopyLatestData $copy): RedirectResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('update', $item);
        $copy->handle($item);
        Toast::success('Copying the latest data. The apps that use it stop until it is in.');

        return back();
    }

    public function check(ImportRun $importRun, ImportRunItem $importItem, CheckImportDomain $check): RedirectResponse
    {
        $item = RouteScope::importItem($importRun, $importItem);
        Gate::authorize('view', $item);
        $check->handle($item);

        return back();
    }
}
