<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\TestStorage;
use App\Http\Controllers\Controller;
use App\Models\Storage\Storage;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** "Test speed" of a storage (D170). */
final class StorageTestController extends Controller
{
    public function store(Request $request, Storage $storage, #[CurrentUser] User $user, TestStorage $test): RedirectResponse
    {
        Gate::authorize('update', $storage);

        $test->handle($storage, $user, $this->auditActor($request, $user));

        return back();
    }
}
