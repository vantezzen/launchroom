<?php

declare(strict_types=1);

use App\Enums\Hibernation\HibernationMode;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\Hibernation\HibernationRecommendation;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\Hibernation;
use Tests\Support\Projects;

/*
| docs/24 §13.6: hibernation is suggested for a lasting service with at most
| 100 requests in 7 days, 50 MB or more on average, live through launchroom
| for 7 days or more, and not dismissed in the last 90 days.
*/

beforeEach(fn () => Projects::useTestKek());

/**
 * A live web service that has been live for $days days with $requests
 * requests and $memoryMb average memory over the last week.
 */
function quietService(int $requests = 12, int $memoryMb = 180, int $days = 8): array
{
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    Deployment::query()->whereKey($instance->active_deployment_id)->update(['finished_at' => now()->subDays($days)]);
    $placement = Hibernation::placement($instance);

    if ($requests > 0) {
        DB::table('request_metric_samples')->insert([
            'server_id' => $world->server->id, 'route_id' => 'rt_'.str_repeat('A', 26), 'resolution' => 10, 'at' => now()->subDays(2)->startOfHour(),
            'service_instance_id' => $instance->id, 'project_id' => $world->project->id, 'requests' => $requests, 'status_2xx' => $requests,
        ]);
    }

    foreach ([1, 2] as $hours) {
        DB::table('workload_metric_samples')->insert([
            'workload_id' => $placement->workload_id, 'resolution' => 10, 'at' => now()->subHours($hours)->startOfHour(),
            'server_id' => $world->server->id, 'service_instance_id' => $instance->id, 'project_id' => $world->project->id, 'mem_mb' => $memoryMb,
        ]);
    }

    return [$world, $instance->refresh()];
}

function recommend(ServiceInstance $instance): ?string
{
    return resolve(HibernationRecommendation::class)->for($instance, resolve(HibernationEligibility::class)->forInstance($instance))?->text;
}

test('a quiet service gets the recommendation with its numbers', function (): void {
    [, $instance] = quietService();

    expect(recommend($instance))->toBe('web had 12 requests in the last 7 days. Hibernation would free about 180 MB.');
});

test('no requests and one request are worded', function (int $requests, string $text): void {
    [, $instance] = quietService(requests: $requests);

    expect(recommend($instance))->toBe($text);
})->with([
    [0, 'web had no requests in the last 7 days. Hibernation would free about 180 MB.'],
    [1, 'web had 1 request in the last 7 days. Hibernation would free about 180 MB.'],
]);

test('the boundaries: 100 requests, 50 MB, 7 days', function (int $requests, int $memoryMb, int $days, bool $shown): void {
    [, $instance] = quietService($requests, $memoryMb, $days);

    expect(recommend($instance) !== null)->toBe($shown);
})->with([
    '100 requests' => [100, 180, 8, true],
    '101 requests' => [101, 180, 8, false],
    '50 MB' => [12, 50, 8, true],
    '49 MB' => [12, 49, 8, false],
    '7 days' => [12, 180, 7, true],
    '6 days' => [12, 180, 6, false],
]);

test('a dismissal holds for 90 days', function (): void {
    [, $instance] = quietService();

    $instance->forceFill(['hibernation_recommendation_dismissed_at' => now()->subDays(89)])->save();
    expect(recommend($instance->refresh()))->toBeNull();

    $instance->forceFill(['hibernation_recommendation_dismissed_at' => now()->subDays(91)])->save();
    expect(recommend($instance->refresh()))->not->toBeNull();
});

test('nothing is suggested when hibernation is on or something blocks it', function (): void {
    [$world, $instance] = quietService();

    $instance->forceFill(['hibernation_mode' => HibernationMode::WakeScreen])->save();
    expect(recommend($instance->refresh()))->toBeNull();

    $instance->forceFill(['hibernation_mode' => null])->save();
    Hibernation::supports($world->server, hibernation: false);
    expect(recommend($instance->refresh()))->toBeNull();
});

test('databases are never suggested', function (): void {
    $world = DeploymentUi::make();
    Hibernation::supports($world->server);

    expect(recommend(Hibernation::instance($world, $world->postgres)))->toBeNull();
});
