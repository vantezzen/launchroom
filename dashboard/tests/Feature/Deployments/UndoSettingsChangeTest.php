<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\RollbackDeployment;
use App\Actions\Deployments\UndoSettingsChange;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Services\UpdateServiceSettings;
use App\Actions\Variables\DeleteVariable;
use App\Actions\Variables\UpdateVariable;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Data\Specs\ChangeItem;
use App\Data\Variables\VariableUpdate;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\DeploymentSummaries;
use App\Queries\EnvironmentLiveStatus;
use App\Queries\PromotionComparison;
use App\Queries\RedeployPreview;
use App\Queries\RollbackPreview;
use App\Queries\SettingsUndo;
use App\Support\Changes\SpecDiff;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| "Undo this change" on a failed deployment and what a redeploy and a
| rollback say about settings (D176, docs/04 §8).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->world = DeploymentUi::make();
});

function undoInstance(DeploymentUi $world): ServiceInstance
{
    return ServiceInstance::query()->where('service_id', $world->web->id)->sole();
}

/** @param array<string, mixed> $deploy */
function undoSetDeploy(DeploymentUi $world, array $deploy): void
{
    $instance = undoInstance($world);
    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), ...$deploy]]));
}

/** Deploys what is staged and lets the new version of web fail. */
function undoFail(DeploymentUi $world): Deployment
{
    resolve(DeployEnvironment::class)->handle($world->production, null, AuditActor::system());

    return undoReportFailure($world, $world->latest($world->web));
}

function undoReportFailure(DeploymentUi $world, Deployment $failed): Deployment
{
    for ($i = 0; $i < 4 && $failed->refresh()->status !== DeploymentStatus::Failed; $i++) {
        $placement = $failed->placements()->first();
        Projects::report($world->server, phases: $placement === null ? [] : [$placement->workload_id => 'failed']);
    }

    expect($failed->status)->toBe(DeploymentStatus::Failed);

    return $failed;
}

/** @return list<string> */
function undoStaged(DeploymentUi $world): array
{
    $environment = $world->production->refresh();

    return array_map(static fn (ChangeItem $item): string => $item->label, SpecDiff::between($environment->lastAppliedRevision?->spec, resolve(CurrentEnvironmentSpec::class)->get($environment))->items);
}

test('undoing the change that broke a deploy brings the live settings back and deploys them', function (): void {
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    $failed = undoFail($this->world);
    $developer = $this->world->member(TeamRole::Developer);

    $this->actingAs($developer)->get(route('deployments.show', $this->world->deploymentArgs($failed)))
        ->assertInertia(fn ($page) => $page->has('detail.undo.items', 1)
            ->where('detail.undo.items.0.path', "services.{$this->world->web->public_id}.deploy.drainSeconds")
            ->where('detail.undo.kept', [])
            ->where('detail.undo.stagesOnly', false));
    expect(collect(resolve(EnvironmentLiveStatus::class)->for($this->world->production)->services)->firstWhere('serviceId', $this->world->web->public_id)->canUndo)->toBeTrue();

    $response = $this->actingAs($developer)->post(route('deployments.undo', $this->world->deploymentArgs($failed)));

    $new = $this->world->latest($this->world->web);
    $response->assertRedirect(route('deployments.show', $this->world->deploymentArgs($new)));
    expect($new->id)->toBeGreaterThan($failed->id)
        ->and(undoInstance($this->world)->deploy->drainSeconds)->toBe(10)
        ->and(undoStaged($this->world))->toBe([]);

    // Undone: the older failure offers it no more.
    $this->actingAs($developer)->post(route('deployments.undo', $this->world->deploymentArgs($failed)))->assertSessionHasErrors('deployment');
});

test('several changes of one deploy go back together, variables included', function (): void {
    $variable = $this->world->variable('GREETING', 'hi');
    $this->world->deploy();
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    resolve(DeleteVariable::class)->handle($variable, AuditActor::system());
    $failed = undoFail($this->world);

    expect(resolve(SettingsUndo::class)->for($failed)->items)->toHaveCount(2);
    resolve(UndoSettingsChange::class)->handle($failed, $this->world->member(TeamRole::Developer), AuditActor::system());

    expect(undoInstance($this->world)->deploy->drainSeconds)->toBe(10)
        ->and(Variable::query()->where('key', 'GREETING')->where('service_id', $this->world->web->id)->exists())->toBeTrue();
});

test('changes staged since stay staged, and the undo only joins them', function (): void {
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    $failed = undoFail($this->world);
    $this->world->variable('STAGED_BY_SOMEBODY', '1');
    $before = $this->world->latest($this->world->web)->id;

    expect(resolve(SettingsUndo::class)->for($failed)->stagesOnly)->toBeTrue();
    $this->actingAs($this->world->member(TeamRole::Developer))
        ->post(route('deployments.undo', $this->world->deploymentArgs($failed)))
        ->assertRedirect(route('staged-changes.show', $this->world->envArgs()));

    expect($this->world->latest($this->world->web)->id)->toBe($before)
        ->and(undoInstance($this->world)->deploy->drainSeconds)->toBe(10)
        ->and(implode("\n", undoStaged($this->world)))->toContain('STAGED_BY_SOMEBODY')->toContain('drainSeconds');
});

test('a setting changed again since is kept and named', function (): void {
    undoSetDeploy($this->world, ['drainSeconds' => 25, 'stopTimeoutSeconds' => 40]);
    $failed = undoFail($this->world);
    undoSetDeploy($this->world, ['drainSeconds' => 30]);

    $undo = resolve(SettingsUndo::class)->for($failed);
    expect($undo->items)->toHaveCount(1)
        ->and($undo->kept)->toHaveCount(1)
        ->and($undo->kept[0])->toContain('changed again since');

    resolve(UndoSettingsChange::class)->handle($failed, $this->world->member(TeamRole::Developer), AuditActor::system());
    expect(undoInstance($this->world)->deploy->drainSeconds)->toBe(30)
        ->and(undoInstance($this->world)->deploy->stopTimeoutSeconds)->toBeNull();
});

test('nothing to undo: a newer deployment, or the same settings as the live version', function (): void {
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    $first = undoFail($this->world);
    // A redeploy repeats the settings applied last, so its failure offers the undo now.
    $repeated = resolve(RedeployService::class)->handle(undoInstance($this->world), null, null, AuditActor::system());
    undoReportFailure($this->world, $repeated);
    expect(resolve(SettingsUndo::class)->for($first->refresh()))->toBeNull()
        ->and(resolve(SettingsUndo::class)->for($repeated->refresh())?->items)->toHaveCount(1);

    undoSetDeploy($this->world, ['drainSeconds' => 10]);
    $this->world->deploy();
    $same = resolve(RedeployService::class)->handle(undoInstance($this->world), null, null, AuditActor::system());
    undoReportFailure($this->world, $same);
    expect(resolve(SettingsUndo::class)->for($same->refresh()))->toBeNull();
});

test('undo needs the right to change and deploy the service', function (): void {
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    $failed = undoFail($this->world);

    $this->actingAs($this->world->member(TeamRole::Viewer))->post(route('deployments.undo', $this->world->deploymentArgs($failed)))->assertForbidden();
    $this->actingAs(DeploymentUi::make()->member(TeamRole::Owner))->post(route('deployments.undo', $this->world->deploymentArgs($failed)))->assertNotFound();
    expect(undoInstance($this->world)->deploy->drainSeconds)->toBe(25);
});

test('a redeploy lists the settings that differ from the live version', function (): void {
    expect(resolve(RedeployPreview::class)->for(undoInstance($this->world)))->toBe([]);
    undoSetDeploy($this->world, ['drainSeconds' => 25]);
    undoFail($this->world);

    // Only for people who can redeploy.
    $this->actingAs($this->world->member(TeamRole::Viewer))
        ->getJson(route('deployments.service.redeploy-preview', $this->world->serviceArgs()))->assertForbidden();
    $this->actingAs($this->world->member(TeamRole::Developer))
        ->getJson(route('deployments.service.redeploy-preview', $this->world->serviceArgs()))
        ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.label', 'web: drainSeconds');
    $this->actingAs(DeploymentUi::make()->member(TeamRole::Owner))
        ->getJson(route('deployments.service.redeploy-preview', $this->world->serviceArgs()))->assertNotFound();
});

test('a rollback names the secrets that go back, never their values', function (): void {
    $secret = $this->world->variable('STRIPE_KEY', 'sk_old_value', VariableType::Secret);
    $this->world->variable('GREETING', 'hi');
    $this->world->deploy();
    $target = $this->world->latest($this->world->web);
    resolve(UpdateVariable::class)->handle($secret, VariableUpdate::from(['value' => 'sk_new_value']), null, AuditActor::system());
    $this->world->deploy();

    $preview = resolve(RollbackPreview::class)->for($target->refresh());
    expect($preview->secrets)->toBe(['STRIPE_KEY'])
        ->and($preview->pausesAutoDeploy)->toBeFalse()
        ->and(json_encode($preview))->not->toContain('sk_old_value')->not->toContain('sk_new_value');
});

test('a live rollback shows on Compare & promote, and a note stays with its deployment', function (): void {
    $first = $this->world->latest($this->world->web);
    $this->world->variable('GREETING', 'hi');
    $this->world->deploy('Greets people now');
    $second = $this->world->latest($this->world->web);

    $summary = resolve(DeploymentSummaries::class)->forInstance(undoInstance($this->world), 10);
    expect(collect($summary)->firstWhere('id', $second->public_id)->note)->toBe('Greets people now')
        ->and(collect($summary)->firstWhere('id', $second->public_id)->canCompare)->toBeFalse();

    resolve(RollbackDeployment::class)->handle($first->refresh(), null, AuditActor::system());
    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->world->server);
    }

    $live = undoInstance($this->world)->activeDeployment;
    expect($live->trigger)->toBe(DeploymentTrigger::Rollback);
    $staging = resolve(CreateEnvironment::class)->handle($this->world->project, new CreateEnvironmentData('staging'), null, AuditActor::system());
    expect(resolve(PromotionComparison::class)->get($this->world->project, $staging, $this->world->production)->rolledBack)->toBe(['web in production']);
});
