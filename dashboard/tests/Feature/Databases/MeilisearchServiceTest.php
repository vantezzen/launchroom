<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Variables\UpdateVariable;
use App\Data\Audit\AuditActor;
use App\Data\Variables\VariableUpdate;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use App\Services\Variables\VariableStore;
use App\Support\Variables\MeilisearchKeys;
use Tests\Support\Projects;

/*
| Meilisearch services (D161): placement fails closed on a server whose
| launchroomd predates the `meilisearch` feature (it would drop
| WorkloadSpec.meilisearch and run the engine without launchroom's search
| and admin keys), and the derived keys follow a master key changed by hand.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    [$this->server] = Projects::server($this->team);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->search = Projects::database($this->project, 'meilisearch', '1.60', 'search');
});

function meilisearchDeployment(object $test): Deployment
{
    $instance = ServiceInstance::query()->where('service_id', $test->search->id)->sole();

    return Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
}

test('a server without the meilisearch feature refuses the deployment and gets no workload', function (): void {
    $features = array_values(array_diff(array_map(static fn (DaemonFeature $f): string => $f->value, DaemonFeature::cases()), [DaemonFeature::Meilisearch->value]));
    $this->server->forceFill(['daemon_features' => $features])->save();

    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    Projects::report($this->server);
    Projects::report($this->server);

    $deployment = meilisearchDeployment($this)->refresh();
    $workloads = collect(Projects::nodeState($this->server->refresh())['workloads'] ?? []);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and((string) $deployment->failure_message)->toBe("Meilisearch needs a newer version of launchroom on {$this->server->name}. Update launchroom on the server, then deploy again.")
        ->and($workloads->pluck('service')->all())->not->toContain($this->search->public_id);
});

test('a server with the feature runs it with launchroom\'s keys', function (): void {
    $this->server->forceFill(['daemon_features' => array_map(static fn (DaemonFeature $f): string => $f->value, DaemonFeature::cases())])->save();

    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    Projects::report($this->server);

    $workload = collect(Projects::nodeState($this->server->refresh())['workloads'] ?? [])->firstWhere('service', $this->search->public_id);

    expect(meilisearchDeployment($this)->refresh()->status)->not->toBe(DeploymentStatus::Failed)
        ->and($workload)->not->toBeNull()
        ->and($workload['meilisearch']['masterKeyEnv'] ?? null)->toBe('MEILI_MASTER_KEY');
});

test('changing the master key by hand derives the search and admin keys again', function (): void {
    $row = fn (string $key): Variable => Variable::query()->where('service_id', $this->search->id)->where('key', $key)->sole();
    $plain = fn (string $key): string => resolve(VariableStore::class)->plaintext($this->project, $row($key));
    $master = str_repeat('m', 40);

    resolve(UpdateVariable::class)->handle($row('MEILI_MASTER_KEY'), VariableUpdate::from(['value' => $master]), null, AuditActor::system());

    expect($plain('MEILI_SEARCH_KEY'))->toBe(MeilisearchKeys::key('search', $master))
        ->and($plain('MEILI_ADMIN_KEY'))->toBe(MeilisearchKeys::key('admin', $master));

    // A derived key replaced by hand is the user's own: it stays.
    resolve(UpdateVariable::class)->handle($row('MEILI_SEARCH_KEY'), VariableUpdate::from(['value' => 'my-own-search-key']), null, AuditActor::system());
    resolve(UpdateVariable::class)->handle($row('MEILI_MASTER_KEY'), VariableUpdate::from(['value' => str_repeat('n', 40)]), null, AuditActor::system());

    expect($plain('MEILI_SEARCH_KEY'))->toBe('my-own-search-key')
        ->and($plain('MEILI_ADMIN_KEY'))->toBe(MeilisearchKeys::key('admin', str_repeat('n', 40)));
});
