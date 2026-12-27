<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\DismissStorageSuggestion;
use App\Http\Controllers\Controller;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\Storage\StorageSuggestions;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/** Suggestions about a service on a disk that is filling up (D170). */
final class StorageSuggestionController extends Controller
{
    /** For the service's Volumes settings, which don't wait for it. */
    public function show(ServiceInstance $serviceInstance, #[CurrentUser] User $user, StorageSuggestions $suggestions): JsonResponse
    {
        Gate::authorize('moveData', $serviceInstance);

        return new JsonResponse(['suggestion' => $suggestions->forService($serviceInstance, $user)]);
    }

    public function dismiss(ServiceInstance $serviceInstance, #[CurrentUser] User $user, DismissStorageSuggestion $dismiss): RedirectResponse
    {
        Gate::authorize('moveData', $serviceInstance);

        $dismiss->handle($serviceInstance, $user);

        return back();
    }
}
