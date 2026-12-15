<?php

declare(strict_types=1);

namespace App\Providers;

use App\Broadcasting\UserBoundPusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class BroadcastingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Private-channel authorizations name the user, so a member's
        // subscriptions can be ended when their access changes (docs/09 R7).
        $manager = $this->app->make(BroadcastManager::class);

        $manager->extend('reverb', fn (Application $app, array $config): UserBoundPusherBroadcaster => new UserBoundPusherBroadcaster(
            $manager->pusher($config),
            ($config['jsonp'] ?? false) === true,
        ));
    }
}
