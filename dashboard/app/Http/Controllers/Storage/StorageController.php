<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\AddStorage;
use App\Actions\Storage\AttachStorage;
use App\Actions\Storage\ConfirmSharedStorage;
use App\Actions\Storage\DetachStorage;
use App\Actions\Storage\RemoveStorage;
use App\Actions\Storage\RenameStorage;
use App\Actions\Storage\RetryStorageSetup;
use App\Data\Servers\DiskGrowthData;
use App\Data\Storage\AddStorageInput;
use App\Data\Storage\RenameStorageInput;
use App\Data\Storage\StorageChoicesQuery;
use App\Enums\ServerStatus;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Http\Toast;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Team;
use App\Models\User;
use App\Queries\Storage\BuiltInDiskPage;
use App\Queries\Storage\DiskGrowth;
use App\Queries\Storage\StoragePages;
use App\Queries\Storage\StorageSuggestions;
use App\Services\Storage\StorageChoices;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Storage (D170): the disks and network shares service data lives on. */
final class StorageController extends Controller
{
    public function index(#[CurrentUser] User $user, #[CurrentTeam] Team $team, StoragePages $pages, StorageSuggestions $suggestions): Response
    {
        Gate::authorize('viewAny', [Storage::class, $team]);

        return Inertia::render('storage/index', [
            'page' => $pages->index($team, $user),
            // Each crowded disk is planned like a move, so the page doesn't wait for it.
            'suggestions' => Inertia::defer(static fn (): array => $suggestions->forTeam($team->id, $user), 'suggestions'),
        ]);
    }

    /** Where a new service can keep its data, for the storage picker. */
    public function choices(StorageChoicesQuery $query, #[CurrentTeam] Team $team, StorageChoices $choices): JsonResponse
    {
        Gate::authorize('viewAny', [Storage::class, $team]);

        return response()->json($choices->for($team->id, $query->kind));
    }

    /** Every server's disks, for "Set up a disk" in another dialog. */
    public function hosts(#[CurrentUser] User $user, #[CurrentTeam] Team $team, StoragePages $pages): JsonResponse
    {
        Gate::authorize('viewAny', [Storage::class, $team]);

        return response()->json($pages->index($team, $user)->servers);
    }

    public function show(Storage $storage, #[CurrentUser] User $user, StoragePages $pages, DiskGrowth $growth): Response
    {
        Gate::authorize('view', $storage);

        return Inertia::render('storage/show', [
            'page' => $pages->show($storage, $user),
            'growth' => Inertia::defer(static fn (): ?DiskGrowthData => $growth->of($storage), 'growth'),
        ]);
    }

    /** A server's built-in disk, which has no storage record. */
    public function builtIn(Server $server, #[CurrentUser] User $user, BuiltInDiskPage $page, StorageSuggestions $suggestions, DiskGrowth $growth): Response
    {
        Gate::authorize('view', $server);
        abort_unless(in_array($server->status, ServerStatus::approved(), true), 404);

        return Inertia::render('storage/built-in', [
            'page' => $page->for($server, $user),
            'suggestions' => Inertia::defer(static fn (): array => $suggestions->forBuiltInDisk($server, $user), 'suggestions'),
            'growth' => Inertia::defer(static fn (): ?DiskGrowthData => $growth->of($server), 'growth'),
        ]);
    }

    public function store(Request $request, Server $server, AddStorageInput $input, #[CurrentUser] User $user, AddStorage $add): RedirectResponse
    {
        Gate::authorize('create', [Storage::class, $server]);

        $add->handle($server, $input, $user, $this->auditActor($request, $user));

        return back();
    }

    public function update(Request $request, Storage $storage, RenameStorageInput $input, #[CurrentUser] User $user, RenameStorage $rename): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $rename->handle($storage, $input->name, $this->auditActor($request, $user));

        return back();
    }

    public function retry(Storage $storage, #[CurrentUser] User $user, RetryStorageSetup $retry): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $retry->handle($storage, $user);

        return back();
    }

    public function confirmShared(Request $request, Storage $storage, #[CurrentUser] User $user, ConfirmSharedStorage $confirm): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $confirm->handle($storage, $user, $this->auditActor($request, $user));

        return back();
    }

    public function detach(Request $request, Storage $storage, #[CurrentUser] User $user, DetachStorage $detach): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $detach->handle($storage, $this->auditActor($request, $user));

        return back();
    }

    public function attach(Request $request, Storage $storage, #[CurrentUser] User $user, AttachStorage $attach): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $attach->handle($storage, $this->auditActor($request, $user));

        return back();
    }

    public function destroy(Request $request, Storage $storage, #[CurrentUser] User $user, RemoveStorage $remove): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $storage);

        $remove->handle($storage, $this->auditActor($request, $user));
        if ($request->expectsJson()) {
            return new JsonResponse(status: 204);
        }

        Toast::success("{$storage->name} was removed. Its files are still on the disk.");

        return to_route('storage.index');
    }
}
