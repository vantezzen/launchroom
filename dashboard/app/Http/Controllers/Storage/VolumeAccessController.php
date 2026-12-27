<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storage;

use App\Actions\Storage\KeepVolumeOnOneServer;
use App\Actions\Storage\ShareVolumeAcrossServers;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** "Use on several servers" for a volume on network storage (D170). */
final class VolumeAccessController extends Controller
{
    public function share(Request $request, ServiceInstance $serviceInstance, Volume $volume, #[CurrentUser] User $user, ShareVolumeAcrossServers $share): RedirectResponse
    {
        Gate::authorize('update', $serviceInstance);
        RouteScope::volume($serviceInstance, $volume);

        $share->handle($serviceInstance, $volume, $this->auditActor($request, $user));

        return back();
    }

    public function keep(Request $request, ServiceInstance $serviceInstance, Volume $volume, #[CurrentUser] User $user, KeepVolumeOnOneServer $keep): RedirectResponse
    {
        Gate::authorize('update', $serviceInstance);
        RouteScope::volume($serviceInstance, $volume);

        $keep->handle($serviceInstance, $volume, $this->auditActor($request, $user));

        return back();
    }
}
