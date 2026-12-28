<?php

declare(strict_types=1);

use App\Enums\ServiceKind;
use App\Enums\ServiceSourceType;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AppUpdates;
use Tests\Support\Projects;

/*
 * "Deploy an image" on New project (U04): the registry tells the port
 * before the project exists, then one image service is created and deployed.
 */

/**
 * Docker Hub serving one image whose config declares $ports, with a
 * matching manifest and config blob (digests checked like the real thing).
 *
 * @param  list<string>  $ports
 */
function fakeImage(string $repository, array $ports, int $status = 200): void
{
    $config = json_encode(['config' => ['ExposedPorts' => array_fill_keys($ports, (object) [])]], JSON_THROW_ON_ERROR);
    $configDigest = 'sha256:'.hash('sha256', $config);
    $manifest = json_encode([
        'schemaVersion' => 2,
        'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
        'config' => ['mediaType' => 'application/vnd.oci.image.config.v1+json', 'digest' => $configDigest, 'size' => strlen($config)],
        'layers' => [],
    ], JSON_THROW_ON_ERROR);
    $digest = 'sha256:'.hash('sha256', $manifest);

    Http::fake(static function (Request $request) use ($repository, $status, $config, $configDigest, $manifest, $digest) {
        $url = $request->url();

        if (! str_contains($url, '/v2/'.$repository.'/')) {
            return Http::response('', 401);
        }

        if ($status !== 200) {
            return Http::response('', $status);
        }

        if (str_contains($url, '/manifests/')) {
            return Http::response($request->method() === 'HEAD' ? '' : $manifest, 200, [
                'Docker-Content-Digest' => $digest,
                'Content-Type' => 'application/vnd.oci.image.manifest.v1+json',
            ]);
        }

        if (str_ends_with($url, '/blobs/'.$configDigest)) {
            return Http::response($config, 200);
        }

        return Http::response('', 404);
    });
}

beforeEach(function (): void {
    Projects::useTestKek();
    AppUpdates::fakeDns();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
});

test('reading an image needs the right to create projects and a readable name', function (): void {
    fakeImage('library/nginx', ['80/tcp']);

    $this->actingAs($this->viewer)->getJson(route('projects.import.image', ['image' => 'nginx:alpine']))->assertForbidden();
    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'Not An Image']))->assertUnprocessable();
});

test('the Add sheet asks for its project: the right to add services there, in any of the person\'s teams', function (): void {
    fakeImage('library/nginx', ['80/tcp']);
    $other = Team::factory()->create();
    $project = Projects::create($other, 'Elsewhere');
    $ask = fn (Project $project): string => route('projects.import.image', ['image' => 'nginx:alpine', 'project' => $project->public_id]);

    $this->actingAs($this->developer)->getJson($ask($project))->assertNotFound();

    $other->memberships()->create(['user_id' => $this->viewer->id, 'role' => TeamRole::Developer]);
    $this->actingAs($this->viewer)->getJson($ask($project))->assertOk()->assertJsonPath('port', 80);
    // The current team is another one, where this person only views.
    $this->actingAs($this->viewer)->getJson($ask(Projects::create($this->team, 'Here')))->assertForbidden();
});

test('the port an image declares is detected, the usual web port first', function (): void {
    fakeImage('library/nginx', ['443/tcp', '80/tcp', '53/udp']);

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'nginx:alpine']))
        ->assertOk()
        ->assertJsonPath('status', 'found')
        ->assertJsonPath('canonical', 'docker.io/library/nginx:alpine')
        ->assertJsonPath('registryLabel', 'Docker Hub')
        ->assertJsonPath('name', 'nginx')
        ->assertJsonPath('ports', [80, 443])
        ->assertJsonPath('port', 80)
        ->assertJsonPath('private', false);
});

test('an image without EXPOSE has no port to suggest', function (): void {
    fakeImage('acme/worker', []);

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'acme/worker:1']))
        ->assertOk()
        ->assertJsonPath('status', 'found')
        ->assertJsonPath('ports', [])
        ->assertJsonPath('port', null);
});

test('a missing image and an unknown registry say what to do', function (): void {
    fakeImage('library/nginx', ['80/tcp']);

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'acme/nope:1']))
        ->assertOk()
        ->assertJsonPath('status', 'not_found')
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'couldn’t find acme/nope:1 on Docker Hub'));

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'nas.local/keycloak/keycloak:26.0']))
        ->assertOk()
        ->assertJsonPath('status', 'needs_sign_in')
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Private registries'));
});

test('images on any public registry are read without sign-in details (D129)', function (): void {
    fakeImage('linuxserver/nginx', ['80/tcp', '443/tcp']);

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'lscr.io/linuxserver/nginx:latest']))
        ->assertOk()
        ->assertJsonPath('status', 'found')
        ->assertJsonPath('registryLabel', 'LinuxServer')
        ->assertJsonPath('port', 80)
        ->assertJsonPath('private', false);
});

test('a registry that is down leaves the port open to choose', function (): void {
    fakeImage('library/nginx', ['80/tcp'], status: 503);

    $this->actingAs($this->developer)->getJson(route('projects.import.image', ['image' => 'nginx:alpine']))
        ->assertOk()
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('port', null);
});

test('creating from an image makes one image service with the port and deploys it', function (): void {
    Queue::fake();
    Projects::server($this->team);

    $this->actingAs($this->viewer)->post(route('projects.import.image.store'), ['name' => 'Web', 'image' => 'nginx:alpine', 'serviceName' => 'nginx', 'port' => 80])
        ->assertForbidden();

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), [
        'name' => 'Web', 'image' => 'nginx:alpine', 'serviceName' => 'nginx', 'port' => 80,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $project = Project::query()->sole();
    $service = Service::query()->where('project_id', $project->id)->sole();
    $instance = ServiceInstance::query()->where('service_id', $service->id)->sole();

    expect($project->name)->toBe('Web')
        ->and($service->kind)->toBe(ServiceKind::Image)
        ->and($service->name)->toBe('nginx')
        ->and($service->source?->type())->toBe(ServiceSourceType::Image)
        ->and($instance->deploy->port)->toBe(80)
        ->and(AuditEvent::query()->where('subject_id', $project->public_id)->where('action', 'project.imported')->exists())->toBeTrue();
});

test('an image without a port runs in the background, and a bad name is refused', function (): void {
    Queue::fake();

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), [
        'name' => 'Bot', 'image' => 'Not An Image', 'serviceName' => 'bot', 'deploy' => false,
    ])->assertSessionHasErrors('image');
    expect(Project::query()->count())->toBe(0);

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), [
        'name' => 'Bot', 'image' => 'acme/bot:2', 'serviceName' => 'bot', 'port' => null, 'deploy' => false,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $service = Service::query()->sole();

    expect(ServiceInstance::query()->where('service_id', $service->id)->sole()->deploy->port)->toBeNull();
});

test('an image service gets its variables, folders, databases and command', function (): void {
    Queue::fake();
    $payload = [
        'name' => 'Blog', 'image' => 'ghost:5', 'serviceName' => 'ghost', 'port' => 2368, 'deploy' => false,
        'startCommand' => ['node', 'current/index.js'],
        'variables' => [['key' => 'MAIL_PASSWORD', 'value' => 'hunter22-mail', 'secret' => true], ['key' => 'url', 'value' => '', 'secret' => false]],
        'databases' => [['engine' => 'mysql', 'name' => 'mysql']],
        'folders' => ['/var/lib/ghost/content'],
    ];

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), [...$payload, 'variables' => [['key' => 'not a name', 'value' => 'leak-me']]])
        ->assertSessionHasErrors('variables.0.key');
    expect(json_encode(session()->getOldInput()))->not->toContain('leak-me')
        ->and(Project::query()->exists())->toBeFalse();

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), [...$payload, 'folders' => ['/proc']])->assertSessionHasErrors();
    expect(Project::query()->exists())->toBeFalse();

    $this->actingAs($this->developer)->post(route('projects.import.image.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

    $ghost = Service::query()->where('name', 'ghost')->sole();
    $instance = $ghost->instances()->sole();
    $variable = Variable::query()->where('service_id', $ghost->id)->whereNull('connection_id')->sole();

    expect($instance->deploy->startCommand)->toBe(['node', 'current/index.js'])
        ->and($instance->volumes()->pluck('mount_path')->all())->toBe(['/var/lib/ghost/content'])
        ->and($variable->key)->toBe('MAIL_PASSWORD')
        ->and($variable->type)->toBe(VariableType::Secret)
        ->and(Variable::query()->where('service_id', $ghost->id)->whereNotNull('connection_id')->exists())->toBeTrue();
});
