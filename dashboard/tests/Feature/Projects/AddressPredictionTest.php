<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AppUpdates;
use Tests\Support\Projects;

/*
 * The free address New project shows before the project exists
 * (GeneratedDomains::predict, docs/05 §5).
 */

beforeEach(function (): void {
    Projects::useTestKek();
    AppUpdates::fakeDns();
    config(['launchroom.domains.localhost' => true]);
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
});

test('only people who can create projects ask for addresses', function (): void {
    $url = route('projects.import.address', ['name' => 'Shop', 'services' => ['web']]);

    $this->getJson($url)->assertUnauthorized();
    $this->actingAs(memberOf($this->team, TeamRole::Viewer))->getJson($url)->assertForbidden();
    $this->actingAs($this->developer)->getJson($url)->assertOk()->assertExactJson(['hostnames' => ['web-production.shop.localhost']]);
    $this->actingAs($this->developer)->getJson(route('projects.import.address', ['name' => 'Shop', 'services' => []]))->assertUnprocessable();
});

test('the address is the one the project gets, with taken names numbered', function (): void {
    Queue::fake();
    $ask = fn (): ?string => $this->actingAs($this->developer)
        ->getJson(route('projects.import.address', ['name' => 'My Shop', 'services' => ['web']]))->json('hostnames.0');

    foreach (['web-production.my-shop.localhost', 'web-production.my-shop-2.localhost'] as $expected) {
        expect($ask())->toBe($expected);

        $this->actingAs($this->developer)->post(route('projects.import.image.store'), [
            'name' => 'My Shop', 'image' => 'nginx:alpine', 'serviceName' => 'web', 'port' => 80, 'deploy' => false,
        ])->assertSessionHasNoErrors();
        $service = Service::query()->latest('id')->firstOrFail();

        expect($service->instances()->sole()->domains()->pluck('hostname')->all())->toBe([$expected]);
    }

    $this->actingAs($this->developer)->getJson(route('projects.import.address', ['name' => 'Two', 'services' => ['app', 'app']]))
        ->assertExactJson(['hostnames' => ['app-production.two.localhost', 'app-2-production.two.localhost']]);
});

test('a name another team uses gives no address and creates nothing', function (): void {
    $other = Team::factory()->create();
    Projects::create($other, 'Shop');

    $this->actingAs($this->developer)->getJson(route('projects.import.address', ['name' => 'Shop', 'services' => ['web']]))
        ->assertExactJson(['hostnames' => [null]]);
    expect(Project::query()->where('team_id', $this->team->id)->exists())->toBeFalse();
});
