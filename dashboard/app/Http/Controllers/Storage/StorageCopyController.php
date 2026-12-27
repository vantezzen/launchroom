<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\DeleteStorageCopy;
use App\Http\Controllers\Controller;
use App\Models\Storage\VolumeCopy;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Old copies of service data (D170). */
final class StorageCopyController extends Controller
{
    public function destroy(Request $request, VolumeCopy $storageCopy, #[CurrentUser] User $user, DeleteStorageCopy $delete): RedirectResponse
    {
        Gate::authorize('delete', $storageCopy);

        $delete->handle($storageCopy, $user, $this->auditActor($request, $user));

        return back();
    }
}
