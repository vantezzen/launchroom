<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\AddNetworkStorage;
use App\Actions\Storage\CancelStorageAddressChange;
use App\Actions\Storage\ChangeStorageAddress;
use App\Actions\Storage\ConfirmPublicStorage;
use App\Actions\Storage\ConnectStorageServer;
use App\Actions\Storage\DisconnectStorageServer;
use App\Data\Storage\AddNetworkStorageInput;
use App\Data\Storage\ConnectStorageInput;
use App\Data\Storage\NetworkAddressInput;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Queries\Storage\NetworkSetups;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Network storage launchroom mounts itself (D170). The dialog that adds one
 * stays open while the server looks for it, so it talks JSON.
 */
final class NetworkStorageController extends Controller
{
    public function store(Request $request, Server $server, AddNetworkStorageInput $input, #[CurrentUser] User $user, AddNetworkStorage $add, NetworkSetups $setups): JsonResponse
    {
        Gate::authorize('create', [Storage::class, $server]);

        return response()->json($setups->of($add->handle($server, $input, $user, $this->auditActor($request, $user))));
    }

    public function show(Storage $storage, NetworkSetups $setups): JsonResponse
    {
        Gate::authorize('update', $storage);

        return response()->json($setups->of($storage));
    }

    public function confirmPublic(Request $request, Storage $storage, #[CurrentUser] User $user, ConfirmPublicStorage $confirm, NetworkSetups $setups): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $storage);

        $storage = $confirm->handle($storage, $user, $this->auditActor($request, $user));

        return $request->expectsJson() ? response()->json($setups->of($storage)) : back();
    }

    public function connect(Request $request, Storage $storage, Server $server, ConnectStorageInput $input, #[CurrentUser] User $user, ConnectStorageServer $connect, NetworkSetups $setups): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $storage);
        Gate::authorize('create', [Storage::class, $server]);

        $storage = $connect->handle($storage, $server, $input->found, $user, $this->auditActor($request, $user));

        return $request->expectsJson() ? response()->json($setups->of($storage)) : back();
    }

    public function disconnect(Request $request, Storage $storage, Server $server, #[CurrentUser] User $user, DisconnectStorageServer $disconnect): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $disconnect->handle($storage, $server, $this->auditActor($request, $user));

        return back();
    }

    public function changeAddress(Request $request, Storage $storage, NetworkAddressInput $input, #[CurrentUser] User $user, ChangeStorageAddress $change): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $change->handle($storage, $input, $user, $this->auditActor($request, $user));

        return back();
    }

    public function cancelAddress(Storage $storage, CancelStorageAddressChange $cancel): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $cancel->handle($storage);

        return back();
    }
}
