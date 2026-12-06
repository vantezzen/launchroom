<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Routing\TeamScopedBindings;
use App\Models\Templates\TeamTemplate;
use App\Services\Templates\TemplateFetcher;
use Illuminate\Support\ServiceProvider;

/**
 * Wiring for a team's own templates (D136): the `{teamTemplate}` binding,
 * the fetcher's private-network switch (local dev only) and the routes.
 */
final class TemplatesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(TemplateFetcher::class)
            ->needs('$allowPrivateNetwork')
            ->giveConfig('launchroom.templates.private_network_urls', false);
    }

    public function boot(): void
    {
        TeamScopedBindings::teamOwned(['teamTemplate' => TeamTemplate::class]);

        $this->loadRoutesFrom(base_path('routes/templates.php'));
    }
}
