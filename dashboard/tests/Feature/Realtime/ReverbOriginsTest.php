<?php

declare(strict_types=1);

use App\Data\Servers\ControlPlaneUrlReportData;
use App\Models\Server;
use App\Services\Realtime\ReverbApplications;
use Laravel\Reverb\Contracts\ApplicationProvider;

/*
 * Reverb takes connections from the dashboard's own hosts only, with a
 * connection cap and per-connection rate limits on (FRONTEND-2, docs/05 §4).
 */

beforeEach(function (): void {
    config([
        'app.url' => 'https://dash.example.com',
        'reverb.apps.provider' => 'launchroom',
        'reverb.apps.apps' => [[
            'key' => 'public-key', 'secret' => 'secret', 'app_id' => '1',
            'options' => [], 'allowed_origins' => [], 'ping_interval' => 60, 'activity_timeout' => 30,
            'max_connections' => 2000, 'max_message_size' => 10_000, 'accept_client_events_from' => 'members',
            'rate_limiting' => ['enabled' => true, 'max_attempts' => 5000, 'decay_seconds' => 10, 'terminate_on_limit' => true],
        ]],
    ]);
});

test('allowed origins are the dashboard’s hosts, loopback and the control-plane URLs servers use', function (): void {
    Server::factory()->online()->create([
        'daemon_control_plane' => new ControlPlaneUrlReportData(state: 'configured', reportedAt: now()->toIso8601ZuluString(), configured: 'http://dashboard:8000'),
    ]);

    $provider = resolve(ApplicationProvider::class);
    $app = $provider->findByKey('public-key');

    expect($provider)->toBeInstanceOf(ReverbApplications::class)
        ->and($app->allowedOrigins())->toContain('dash.example.com', 'localhost', 'dashboard')
        ->and($app->allowedOrigins())->not->toContain('*')
        ->and($app->maxConnections())->toBe(2000)
        ->and($app->usesRateLimiting())->toBeTrue();
});

test('an explicit wildcard is kept as configured', function (): void {
    config(['reverb.apps.apps.0.allowed_origins' => ['*']]);

    expect(resolve(ApplicationProvider::class)->findByKey('public-key')->allowedOrigins())->toBe(['*']);
});

test('the shipped config caps connections and turns rate limiting on', function (): void {
    $config = require base_path('config/reverb.php');
    $app = $config['apps']['apps'][0];

    expect($config['apps']['provider'])->toBe('launchroom')
        ->and($app['allowed_origins'])->not->toContain('*')
        ->and($app['max_connections'])->toBeGreaterThan(0)
        ->and($app['rate_limiting']['enabled'])->toBeTrue()
        ->and($app['rate_limiting']['terminate_on_limit'])->toBeTrue();
});
