<?php

declare(strict_types=1);

use App\Actions\Blueprints\CreateProjectFromBlueprint;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Servers\PrepareNodeStateRender;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintFirewallException;
use App\Data\Blueprints\BlueprintScaling;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Security\WafExclusionData;
use App\Data\Services\HealthcheckSettings;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DatabaseEngine;
use App\Enums\HealthcheckType;
use App\Enums\Security\WafExclusionOrigin;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Security\WafExclusion;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Queries\Security\ServiceFirewall;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| D137 applied: a template's firewall exceptions, health check port,
| private ports and database sizes land on the services it creates, like
| the same settings made by hand.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
});

function formatBlueprint(): ProjectBlueprint
{
    return new ProjectBlueprint('Files', [
        new BlueprintService(key: 'events', name: 'ClickHouse', kind: ServiceKind::Database, database: new BlueprintDatabase(DatabaseEngine::ClickHouse, '26.8'), scaling: new BlueprintScaling(cpus: 2.0, memoryMb: 4096)),
        new BlueprintService(
            key: 'files',
            name: 'Files',
            kind: ServiceKind::Image,
            image: 'ghcr.io/acme/files:1.0@sha256:'.str_repeat('a', 64),
            port: 80,
            public: true,
            healthcheck: new HealthcheckSettings(HealthcheckType::Http, '/health/ready', port: 9000),
            privatePorts: [5672],
            firewallExceptions: [new BlueprintFirewallException(911100, '/remote.php/'), new BlueprintFirewallException(920340, '/remote.php/')],
        ),
    ]);
}

function formatProject(Team $team, mixed $owner): Project
{
    return resolve(CreateProjectFromBlueprint::class)->handle($team, 'Files', formatBlueprint(), null, null, ['source' => 'template', 'template' => 'files'], $owner, AuditActor::user($owner));
}

function formatInstance(Project $project, string $slug, ?int $environmentId = null): ServiceInstance
{
    $service = Service::query()->where('project_id', $project->id)->where('slug', $slug)->sole();

    return ServiceInstance::query()->where('service_id', $service->id)->where('environment_id', $environmentId ?? $project->production()->sole()->id)->sole();
}

test('a template’s firewall exceptions, health port, private ports and database size are applied like settings made by hand', function (): void {
    $project = formatProject($this->team, $this->owner);
    $files = formatInstance($project, 'files');
    $events = formatInstance($project, 'clickhouse');
    $exclusions = WafExclusion::query()->where('service_instance_id', $files->id)->orderBy('rule_id')->get();

    expect($files->deploy->privatePorts)->toBe([5672])
        ->and($files->deploy->healthcheck->port)->toBe(9000)
        ->and($files->deploy->healthcheck->path)->toBe('/health/ready')
        ->and($events->scaling->memoryMb)->toBe(4096)
        ->and($events->scaling->cpus)->toBe(2.0)
        ->and($events->scaling->replicas)->toBe(1)
        ->and($exclusions->map(static fn (WafExclusion $x): array => [$x->rule_id, $x->path_prefix, $x->origin, $x->created_by])->all())->toBe([
            [911100, '/remote.php/', WafExclusionOrigin::Template, $this->owner->id],
            [920340, '/remote.php/', WafExclusionOrigin::Template, $this->owner->id],
        ])
        ->and(AuditEvent::query()->where('action', AuditAction::WafExclusionAdded->value)->count())->toBe(2);

    $listed = resolve(ServiceFirewall::class)->handle($files, $this->owner);

    expect(array_map(static fn (WafExclusionData $x): bool => $x->fromTemplate, $listed->exclusions))->toBe([true, true]);
});

test('a new environment keeps the template’s exceptions but not the ones people added', function (): void {
    $project = formatProject($this->team, $this->owner);
    $files = formatInstance($project, 'files');
    WafExclusion::query()->create(['team_id' => $this->team->id, 'service_instance_id' => $files->id, 'rule_id' => 942100, 'path_prefix' => '/search', 'created_by' => $this->owner->id]);

    $staging = resolve(CreateEnvironment::class)->handle($project, new CreateEnvironmentData('staging', $project->production()->sole()->public_id), null, AuditActor::system());
    $copy = formatInstance($project, 'files', $staging->id);

    expect(WafExclusion::query()->where('service_instance_id', $copy->id)->orderBy('rule_id')->pluck('rule_id')->all())->toBe([911100, 920340])
        ->and($copy->deploy->privatePorts)->toBe([5672]);
});

test('the health check port reaches launchroomd when it announces probePort, else the service port is checked over TCP', function (): void {
    [$server] = Projects::server($this->team);
    $blueprint = formatBlueprint();
    $files = $blueprint->services[1];
    $files->image = 'nginx@'.Projects::DIGEST;
    $files->firewallExceptions = [];
    $project = resolve(CreateProjectFromBlueprint::class)->handle($this->team, 'Files', new ProjectBlueprint('Files', [$files]), null, null, ['source' => 'template'], $this->owner, AuditActor::user($this->owner));
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());

    $render = static function (Server $server): array {
        resolve(PrepareNodeStateRender::class)->handle($server->refresh());
        $render = resolve(RenderNodeState::class)->handle($server->refresh());
        expect($render->error)->toBeNull()
            ->and(ProtocolSchemas::errors('node-state', $render->version->document))->toBe([]);

        return json_decode($render->version->document, true, 64, JSON_THROW_ON_ERROR);
    };
    $files = static fn (array $state): array => collect($state['workloads'])->firstWhere('port', 80) ?? [];

    $old = $files($render($server));

    expect($old['health']['type'])->toBe('tcp')
        ->and($old['health'])->not->toHaveKey('port');

    $server->forceFill(['daemon_features' => [DaemonFeature::ProbePort->value]])->save();
    $new = $files($render($server));

    expect($new['health'])->toMatchArray(['type' => 'http', 'path' => '/health/ready', 'port' => 9000]);
});
