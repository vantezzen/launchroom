<?php

declare(strict_types=1);

use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Services\Domains\GeneratedDomains;
use Tests\Support\Projects;

/*
 * Project slugs are unique per team only, but every host under one project
 * label of the platform domain is same-site: a label belongs to one team
 * (INGRESS-6, docs/05 §5).
 */

beforeEach(function (): void {
    Projects::useTestKek();
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com'])->save();
});

function suffixOf(Project $project): string
{
    return substr(strtolower(substr($project->public_id, 4)), -6);
}

test('another team’s project with the same slug gets its own label', function (): void {
    $first = Projects::create(Team::factory()->create(), 'shop');
    Projects::image($first, 'web');

    $second = Projects::create(Team::factory()->create(), 'shop');
    Projects::image($second, 'admin');

    expect(Domain::query()->where('team_id', $first->team_id)->sole()->hostname)->toBe('web-production.shop.apps.example.com')
        ->and(Domain::query()->where('team_id', $second->team_id)->sole()->hostname)->toBe('admin-production.shop-'.suffixOf($second).'.apps.example.com');
});

test('the first team keeps the plain label even before it has any hosts', function (): void {
    $first = Projects::create(Team::factory()->create(), 'shop');
    $second = Projects::create(Team::factory()->create(), 'shop');
    Projects::image($second, 'web');
    Projects::image($first, 'web');

    expect(Domain::query()->where('team_id', $first->team_id)->sole()->hostname)->toBe('web-production.shop.apps.example.com')
        ->and(Domain::query()->where('team_id', $second->team_id)->sole()->hostname)->toBe('web-production.shop-'.suffixOf($second).'.apps.example.com');
});

test('deployment URLs and branch aliases stay under the team’s own label', function (): void {
    $first = Projects::create(Team::factory()->create(), 'shop');
    Projects::image($first, 'web');
    $second = Projects::create(Team::factory()->create(), 'shop');
    $service = Projects::image($second, 'web');

    $generated = resolve(GeneratedDomains::class);

    expect($generated->hostnameWith($service, 'git-main', $second))->toBe('web-git-main.shop-'.suffixOf($second).'.apps.example.com')
        ->and($generated->hostnameWith(Service::query()->where('project_id', $first->id)->sole(), 'git-main', $first))->toBe('web-git-main.shop.apps.example.com');
});

test('a slug that equals another team’s label does not share its hosts', function (): void {
    $first = Projects::create(Team::factory()->create(), 'shop');
    $second = Projects::create(Team::factory()->create(), 'shop');
    Projects::image($second, 'web');
    $label = 'shop-'.suffixOf($second);

    // A third team names its project like the second team's label.
    $third = Projects::create(Team::factory()->create(), $label);
    $service = Projects::image($third, 'api');

    expect(Domain::query()->where('team_id', $third->team_id)->sole()->hostname)->not->toEndWith('.'.$label.'.apps.example.com')
        ->and($first->slug)->toBe('shop')
        ->and($service->slug)->toBe('api');
});
