<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Actions\Servers\ReplaceServer;
use App\Actions\Servers\RestoreLeftOut;
use App\Actions\Servers\RestoreReplacementBackup;
use App\Data\Servers\ReplacementBackupInput;
use App\Data\Servers\ReplaceServerData;
use App\Data\Servers\RestoreLeftOutData;
use App\Data\Storage\StorageStepInput;
use App\Http\Controllers\Controller;
use App\Http\Toast;
use App\Models\Server;
use App\Models\User;
use App\Queries\ServerReplacementPage;
use App\Queries\Storage\StorageSteps;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Servers → (dead server) → Replace server (docs/14 §5.3): pick a
 * replacement, choose which stateful services to restore from their latest
 * backups, then follow the progress on the same page.
 */
final class ServerReplacementController extends Controller
{
    public function show(Server $server, #[CurrentUser] User $user, ServerReplacementPage $page): Response
    {
        Gate::authorize('replace', $server);

        return Inertia::render('servers/replace', $page->for($server, $user));
    }

    public function store(Request $request, Server $server, ReplaceServerData $data, #[CurrentUser] User $user, ReplaceServer $replace): RedirectResponse
    {
        Gate::authorize('replace', $server);
        $replacement = $server->onlineTeammate($data->replacement, 'replacement');
        $replace->handle($server, $replacement, $data->restore, $user, $this->auditActor($request, $user), places: $data->places, confirmed: $data->confirmed, sourceOff: $data->sourceOff);

        Toast::success("{$replacement->name} is taking over from {$server->name}.");

        return to_route('servers.replace', $server);
    }

    /** Where the data goes on the server that takes over (D170). */
    public function storage(Server $server, StorageStepInput $input, #[CurrentUser] User $user, StorageSteps $steps): JsonResponse
    {
        Gate::authorize('replace', $server);
        $new = $server->replacedBy ?? $server->onlineTeammate((string) $input->target, 'target');

        return response()->json($steps->replace($server, $new, $input->places, $input->restore, $user));
    }

    /** The backup, for archived changes that couldn't be restored so far. */
    public function backup(Request $request, Server $server, ReplacementBackupInput $data, #[CurrentUser] User $user, RestoreReplacementBackup $restore): RedirectResponse
    {
        Gate::authorize('replace', $server);
        $restore->handle($server, $data->instance, $this->auditActor($request, $user));
        Toast::success('Restoring the backup.');

        return back();
    }

    /** Brings back services that were left out of the replacement. */
    public function leftOut(Request $request, Server $server, RestoreLeftOutData $data, #[CurrentUser] User $user, RestoreLeftOut $restore): RedirectResponse
    {
        Gate::authorize('replace', $server);
        $replacement = $restore->handle($server, $user, $this->auditActor($request, $user), $data->places, $data->confirmed);
        Toast::success("Restoring to {$replacement->newServer->name}.");

        return to_route('servers.replace', $server);
    }
}
