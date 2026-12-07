<?php

declare(strict_types=1);

namespace App\Http\Controllers\Imports;

use App\Actions\Imports\ConnectDockerHost;
use App\Actions\Imports\ConnectImportSource;
use App\Actions\Imports\ReconnectImportSource;
use App\Actions\Imports\RemoveImportSource;
use App\Actions\Imports\StartDiscovery;
use App\Actions\Imports\UpdateImportSource;
use App\Data\Imports\Inputs\ConnectDockerHostData;
use App\Data\Imports\Inputs\ConnectImportSourceData;
use App\Data\Imports\Inputs\ReconnectImportSourceData;
use App\Data\Imports\Inputs\UpdateImportSourceData;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Connected platforms (docs/25 §2): connect one (verify, seal the token,
 * start reading), keep it after the run, give it a new token, remove it,
 * or start another import from a kept one.
 */
final class ImportSourceController extends Controller
{
    public function store(Request $request, ConnectImportSourceData $data, #[CurrentTeam] Team $team, #[CurrentUser] User $user, ConnectImportSource $connect): RedirectResponse
    {
        Gate::authorize('create', [ImportSource::class, $team]);
        Gate::authorize('create', [ImportRun::class, $team]);

        $run = $connect->handle($team, $data, $user, $this->auditActor($request, $user));

        return to_route('imports.show', $run);
    }

    /** Reads one of the team's servers as a plain Docker host (D143). */
    public function dockerHost(Request $request, ConnectDockerHostData $data, #[CurrentTeam] Team $team, #[CurrentUser] User $user, ConnectDockerHost $connect): RedirectResponse
    {
        Gate::authorize('create', [ImportSource::class, $team]);
        Gate::authorize('create', [ImportRun::class, $team]);

        return to_route('imports.show', $connect->handle($team, $data, $user, $this->auditActor($request, $user)));
    }

    public function update(ImportSource $importSource, UpdateImportSourceData $data, UpdateImportSource $update): RedirectResponse
    {
        Gate::authorize('update', $importSource);
        $update->handle($importSource, $data);

        return back();
    }

    public function token(Request $request, ImportSource $importSource, ReconnectImportSourceData $data, #[CurrentUser] User $user, ReconnectImportSource $reconnect): RedirectResponse
    {
        Gate::authorize('update', $importSource);
        $reconnect->handle($importSource, $data, $this->auditActor($request, $user));
        Toast::success("Connected to {$importSource->kind->label()} again.");

        return back();
    }

    public function destroy(Request $request, ImportSource $importSource, #[CurrentUser] User $user, RemoveImportSource $remove): RedirectResponse
    {
        Gate::authorize('delete', $importSource);
        $remove->handle($importSource, $this->auditActor($request, $user));
        Toast::success("{$importSource->label} is disconnected. Revoke its token at {$importSource->kind->label()} too.");

        return back();
    }

    public function run(ImportSource $importSource, #[CurrentUser] User $user, StartDiscovery $start): RedirectResponse
    {
        Gate::authorize('update', $importSource);
        Gate::authorize('create', [ImportRun::class, $importSource->team]);

        return to_route('imports.show', $start->handle($importSource, $user));
    }
}
