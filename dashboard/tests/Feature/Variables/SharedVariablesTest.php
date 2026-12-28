<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\Variable;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| Shared variables made in the interface (D177): a project route on the same
| action, edited and removed through the routes every variable has.
*/

beforeEach(fn () => Projects::useTestKek());

test('a developer adds, edits and removes a shared variable; its secret value stays hidden', function (): void {
    $world = DeploymentUi::make();
    $developer = $world->member(TeamRole::Developer);
    $payload = ['key' => 'SHARED_TOKEN', 'value' => 'shared_never_shown', 'type' => 'secret', 'targets' => [['environmentId' => $world->production->public_id]]];

    $this->actingAs($world->member(TeamRole::Viewer))->postJson(route('variables.shared.store', $world->envArgs()), $payload)->assertForbidden();
    $id = $this->actingAs($developer)->postJson(route('variables.shared.store', $world->envArgs()), $payload)->assertCreated()->json('id');

    $variable = Variable::query()->where('public_id', $id)->sole();
    expect($variable->service_id)->toBeNull()->and($variable->project_id)->toBe($world->project->id);

    $view = $this->actingAs($developer)->getJson(route('variables.index', $world->serviceArgs()))->assertOk();
    $row = collect($view->json('shared'))->firstWhere('key', 'SHARED_TOKEN');
    expect($row['id'])->toBe($id)
        ->and($row['canEdit'])->toBeTrue()
        ->and($row['targets'])->toHaveCount(1)
        ->and($view->getContent())->not->toContain('shared_never_shown');

    $args = [...$world->envArgs(), 'variable' => $id];
    $this->actingAs($developer)->patchJson(route('variables.update', $args), ['value' => 'next'])->assertNoContent();
    $this->actingAs($developer)->deleteJson(route('variables.destroy', $args))->assertNoContent();
    expect(Variable::query()->where('public_id', $id)->exists())->toBeFalse();
});

test('another team’s project is not found', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();

    $this->actingAs($world->member(TeamRole::Owner))
        ->postJson(route('variables.shared.store', $other->envArgs()), ['key' => 'X', 'value' => '1', 'type' => 'config', 'targets' => []])
        ->assertNotFound();
});
