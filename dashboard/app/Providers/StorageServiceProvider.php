<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Routing\TeamScopedBindings;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\VolumeCopy;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Wiring for Storage (D170): the `{storage}`, `{storageCopy}` and
 * `{storageMove}` bindings and the web routes. A removed storage and a
 * deleted copy aren't found.
 */
final class StorageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        TeamScopedBindings::define('storage', Storage::class, static function (Builder $query, User $user): void {
            $query->whereIn('team_id', $user->teamIdsQuery())->whereNull('removed_at');
        });
        TeamScopedBindings::define('storageCopy', VolumeCopy::class, static function (Builder $query, User $user): void {
            $query->whereIn('team_id', $user->teamIdsQuery())->whereNull('deleted_at');
        });
        TeamScopedBindings::teamOwned(['storageMove' => StorageMove::class]);

        // One budget for everything that makes a server ask an address on the network (docs/09 §6.7).
        RateLimiter::for('network-storage', static fn (Request $request): Limit => Limit::perMinute(6)->by((string) ($request->user()->id ?? $request->ip())));

        $this->loadRoutesFrom(base_path('routes/storage.php'));
    }
}
