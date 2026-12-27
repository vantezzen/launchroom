<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\CloseTakeover;
use App\Http\Controllers\Controller;
use App\Models\Moves\VolumeTakeover;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TakeoverController extends Controller
{
    public function close(Request $request, VolumeTakeover $storageTakeover, #[CurrentUser] User $user, CloseTakeover $close): RedirectResponse
    {
        Gate::authorize('close', $storageTakeover);

        $close->handle($storageTakeover, $user, $this->auditActor($request, $user));

        return back();
    }
}
