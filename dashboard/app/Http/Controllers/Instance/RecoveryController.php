<?php

declare(strict_types=1);

namespace App\Http\Controllers\Instance;

use App\Actions\Instance\ChooseVolumeData;
use App\Actions\Instance\FinishRecovery;
use App\Actions\Instance\RebuildMissingImages;
use App\Actions\Instance\ReplacePreviousControlPlane;
use App\Data\Instance\ChooseVolumeDataInput;
use App\Data\Instance\ReplacePreviousControlPlaneData;
use App\Data\Storage\StorageStepInput;
use App\Enums\ToastType;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Models\User;
use App\Models\Volume;
use App\Queries\RecoveryChecklist;
use App\Queries\Storage\StorageSteps;
use App\Services\Instance\RecoveryMode;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recovery mode after `install.sh --restore` (docs/14 §5.2), instance owners
 * only: the checklist, replacing the previous control-plane server with this
 * one, rebuilding images that are gone from the registry, and finishing.
 */
final class RecoveryController extends Controller
{
    public function show(Request $request, RecoveryChecklist $checklist): Response
    {
        Gate::authorize('manageInstance');

        return Inertia::render('recovery', $checklist->get($request->boolean('images')));
    }

    public function replace(Request $request, ReplacePreviousControlPlaneData $data, #[CurrentUser] User $user, ReplacePreviousControlPlane $replace): RedirectResponse
    {
        Gate::authorize('manageInstance');
        abort_unless(RecoveryMode::active(), 409, 'Recovery mode is not active.');

        $replacement = $replace->handle($user, $this->auditActor($request, $user), $data->places, $data->confirmed);
        Toast::success("{$replacement->newServer->name} took over from {$replacement->oldServer->name}.");

        return to_route('recovery.show');
    }

    /** Where the old server's data goes on the new one (D170). */
    public function storage(StorageStepInput $input, #[CurrentUser] User $user, StorageSteps $steps): JsonResponse
    {
        Gate::authorize('manageInstance');
        abort_unless(RecoveryMode::active(), 409, 'Recovery mode is not active.');
        [$previous, $current] = RecoveryMode::servers();
        abort_unless($previous instanceof Server && $current instanceof Server, 404);

        return response()->json($steps->replace($previous, $current, $input->places, null, $user));
    }

    /** Which of the places a volume's data was found in is current (D170). */
    public function data(Request $request, Volume $volume, ChooseVolumeDataInput $input, #[CurrentUser] User $user, ChooseVolumeData $choose): RedirectResponse
    {
        Gate::authorize('manageInstance');
        $choose->handle($volume, $input->doubt, $this->auditActor($request, $user));
        Toast::success("{$volume->serviceInstance->service->name} starts with that data.");

        return to_route('recovery.show');
    }

    public function rebuild(Request $request, #[CurrentUser] User $user, RebuildMissingImages $rebuild): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $result = $rebuild->handle($user, $this->auditActor($request, $user));
        Toast::flash($result['failed'] === [] ? ToastType::Success : ToastType::Error, $result['failed'] === []
            ? "Rebuilding {$result['started']} services from their recorded commits."
            : "Rebuilding {$result['started']} services; ".count($result['failed']).' could not start: '.implode(' ', $result['failed']));

        return to_route('recovery.show');
    }

    public function finish(Request $request, #[CurrentUser] User $user, FinishRecovery $finish): RedirectResponse
    {
        Gate::authorize('manageInstance');

        $finish->handle($this->auditActor($request, $user));
        Toast::success('Recovery finished.');

        return to_route('servers.index');
    }
}
