<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Services\BucketSource;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupSubject;
use App\Enums\DomainKind;
use App\Enums\StorageEngine;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use App\Models\Volume;
use App\Services\Backups\BackupSubjects;
use Tests\Support\Projects;

/*
| Bucket services (D144): S3 storage on versitygw with the buckets
| launchroomd creates, private by default, connected like a database.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->store = route('projects.services.store', [$this->project, $this->production]);
    $this->bucket = ['name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'uploads'], ['name' => 'avatars', 'public' => true]]];
});

test('adding a Bucket service makes a private versitygw with a volume and generated keys', function (): void {
    $this->actingAs($this->viewer)->post($this->store, $this->bucket)->assertForbidden();
    $this->actingAs($this->developer)->post($this->store, ['name' => 'storage', 'kind' => 'bucket'])->assertSessionHasErrors('buckets');
    $this->actingAs($this->developer)->post($this->store, ['name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'Not_A_Bucket']]])->assertSessionHasErrors();
    $this->actingAs($this->developer)->post($this->store, ['name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'same'], ['name' => 'same']]])->assertSessionHasErrors('buckets');
    $this->actingAs($this->developer)->post($this->store, $this->bucket)->assertRedirect();

    $service = Service::query()->sole();
    $instance = ServiceInstance::query()->where('service_id', $service->id)->sole();
    $source = $service->source;

    expect($source)->toBeInstanceOf(BucketSource::class)
        ->and($source->engine)->toBe(StorageEngine::Versitygw)
        ->and($source->version)->toBe('1.9')
        ->and($source->names())->toBe(['uploads', 'avatars'])
        ->and($instance->deploy->port)->toBe(7070)
        ->and($instance->deploy->startCommand)->toBe(['posix', '/data'])
        ->and(Volume::query()->where('service_instance_id', $instance->id)->sole()->mount_path)->toBe('/data')
        ->and(Domain::query()->where('service_instance_id', $instance->id)->where('kind', DomainKind::Generated->value)->exists())->toBeFalse()
        ->and(Variable::query()->where('service_id', $service->id)->pluck('key')->sort()->values()->all())
        ->toBe(['ROOT_ACCESS_KEY', 'ROOT_SECRET_KEY', 'S3_ACCESS_KEY_ID', 'S3_ENDPOINT', 'S3_FORCE_PATH_STYLE', 'S3_REGION', 'S3_SECRET_ACCESS_KEY'])
        ->and(BackupSubjects::for($instance))->toBe(BackupSubject::Volume);
});

test('it deploys the pinned image with its buckets for launchroomd to create', function (): void {
    [$server, $keypair] = Projects::server($this->team);
    $server->forceFill(['daemon_features' => ['bucketService']])->save();
    $this->actingAs($this->developer)->post($this->store, $this->bucket)->assertRedirect();

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    expect(Deployment::query()->latest('id')->firstOrFail()->image)->toStartWith('127.0.0.1:5000/mirror/docker.io/versity/versitygw@sha256:');

    $workload = collect(Projects::nodeState($server->refresh())['workloads'])->sole();
    $env = Projects::openEnv($workload['env']['sealed'], $keypair);

    expect($workload['args'])->toBe(['posix', '/data'])
        ->and($workload['port'])->toBe(7070)
        ->and($workload['capabilities'] ?? [])->toBe([])
        ->and($workload['mounts'][0]['target'])->toBe('/data')
        ->and($workload['mounts'][0])->not->toHaveKey('initOwner')
        ->and($workload['buckets'])->toBe([
            'port' => 7070, 'accessKeyEnv' => 'ROOT_ACCESS_KEY', 'secretKeyEnv' => 'ROOT_SECRET_KEY', 'region' => 'us-east-1',
            'buckets' => [['name' => 'uploads'], ['name' => 'avatars', 'public' => true]],
        ])
        ->and(strlen($env['ROOT_ACCESS_KEY']))->toBe(20)
        ->and(strlen($env['ROOT_SECRET_KEY']))->toBe(40)
        ->and($env['S3_ACCESS_KEY_ID'])->toBe($env['ROOT_ACCESS_KEY'])
        ->and($env['S3_ENDPOINT'])->toBe('http://storage:7070')
        ->and($env['S3_BUCKET'])->toBe('uploads');

    // A server without the feature runs it without the bucket list (dropped field).
    $server->forceFill(['daemon_features' => []])->save();
    resolve(RenderNodeState::class)->handle($server->refresh());

    expect(collect(Projects::nodeState($server->refresh())['workloads'])->first())->not->toHaveKey('buckets');
});

test('apps connect to it privately with S3 and AWS variables', function (): void {
    $this->actingAs($this->developer)->post($this->store, $this->bucket)->assertRedirect();
    $storage = Service::query()->where('slug', 'storage')->sole();
    $api = Projects::image($this->project, 'api');
    $store = route('projects.connections.store', [$this->project, $this->production]);

    $this->actingAs($this->developer)->post($store, ['from' => $api->public_id, 'to' => $storage->public_id, 'mode' => 'public'])->assertSessionHasErrors('mode');
    $this->actingAs($this->developer)->post($store, ['from' => $api->public_id, 'to' => $storage->public_id])->assertRedirect();

    $connection = Connection::query()->sole();

    expect($connection->injected)->toEqualCanonicalizing([
        'S3_ENDPOINT', 'S3_REGION', 'S3_BUCKET', 'S3_ACCESS_KEY_ID', 'S3_SECRET_ACCESS_KEY', 'S3_FORCE_PATH_STYLE',
        'AWS_ENDPOINT_URL_S3', 'AWS_REGION', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY',
    ]);
});

test('its buckets change project-wide, staged and audited', function (): void {
    $this->actingAs($this->developer)->post($this->store, $this->bucket)->assertRedirect();
    $storage = Service::query()->sole();
    $route = route('projects.services.buckets', [$this->project, $this->production, $storage]);

    $this->actingAs($this->viewer)->patch($route, ['buckets' => [['name' => 'uploads']]])->assertForbidden();
    $this->actingAs($this->developer)->patch($route, ['buckets' => []])->assertSessionHasErrors('buckets');
    $this->actingAs($this->developer)->patch($route, ['buckets' => [['name' => 'uploads', 'public' => true], ['name' => 'exports']]])->assertRedirect();

    $source = $storage->refresh()->source;
    expect($source)->toBeInstanceOf(BucketSource::class)
        ->and($source->toArray()['buckets'])->toBe([['name' => 'uploads', 'public' => true], ['name' => 'exports', 'public' => false]])
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceBucketsChanged->value)->sole()->meta)
        ->toMatchArray(['from' => ['uploads', 'avatars (public)'], 'to' => ['uploads (public)', 'exports']]);

    $image = Projects::image($this->project, 'web');
    $this->actingAs($this->developer)->patch(route('projects.services.buckets', [$this->project, $this->production, $image]), ['buckets' => [['name' => 'x1y']]])
        ->assertSessionHasErrors('buckets');

    $this->actingAs($this->viewer)->get(route('projects.services.show', [$this->project, $this->production, $storage, 'settings']))
        ->assertInertia(fn ($page) => $page->where('panel.settings.source.type', 'bucket')->where('panel.settings.source.buckets.0.name', 'uploads'));
});
