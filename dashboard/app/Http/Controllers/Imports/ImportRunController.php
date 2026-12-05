<?php

declare(strict_types=1);

namespace App\Http\Controllers\Imports;

use App\Actions\Imports\AnswerImportQuestion;
use App\Actions\Imports\CancelImportRun;
use App\Actions\Imports\RetryDiscovery;
use App\Actions\Imports\SaveImportChoices;
use App\Actions\Imports\StartImportRun;
use App\Data\Imports\Inputs\AnswerImportQuestionData;
use App\Data\Imports\Inputs\SaveImportChoicesData;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Imports\ImportRun;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * One import (docs/25 §6, §8): choices and answers (the plan is computed
 * again from them), start, read the source again, cancel.
 */
final class ImportRunController extends Controller
{
    public function choices(ImportRun $importRun, SaveImportChoicesData $data, SaveImportChoices $save): RedirectResponse
    {
        Gate::authorize('update', $importRun);
        $save->handle($importRun, $data);

        return back();
    }

    public function answer(ImportRun $importRun, AnswerImportQuestionData $data, AnswerImportQuestion $answer): RedirectResponse
    {
        Gate::authorize('update', $importRun);
        $answer->handle($importRun, $data);

        return back();
    }

    public function start(Request $request, ImportRun $importRun, #[CurrentUser] User $user, StartImportRun $start): RedirectResponse
    {
        Gate::authorize('update', $importRun);
        $start->handle($importRun, $user, $this->auditActor($request, $user));
        Toast::success('Importing. Your apps on the old platform keep running until you switch domains.');

        return to_route('imports.show', $importRun);
    }

    public function discover(ImportRun $importRun, RetryDiscovery $retry): RedirectResponse
    {
        Gate::authorize('update', $importRun);
        $retry->handle($importRun);

        return to_route('imports.show', $importRun);
    }

    public function cancel(Request $request, ImportRun $importRun, #[CurrentUser] User $user, CancelImportRun $cancel): RedirectResponse
    {
        Gate::authorize('cancel', $importRun);
        $cancel->handle($importRun, $this->auditActor($request, $user));
        Toast::success('The import is cancelled. Projects it created stay.');

        return to_route('imports.show', $importRun);
    }
}
