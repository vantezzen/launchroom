<?php

declare(strict_types=1);

use App\Actions\Buckets\AdvanceBucketBackings;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CopyEnvironmentIntent;
use App\Contracts\DnsResolver;
use App\Data\Audit\AuditActor;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\Buckets\StorageProvider;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\EnvironmentKind;
use App\Enums\NodeStatusReason;
use App\Enums\PromotionClass;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Buckets\BucketBacking;
use App\Models\Connection;
use App\Models\DaemonTask;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use App\Queries\CanvasGraph;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Crypto\SealedColumns;
use App\Services\Promotions\PromotionSnapshots;
use App\Services\Variables\VariableStore;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Projects;

/*
| A Bucket service's files at a provider, per environment (D150): checked
| read-only, keys sealed and never in props, the same variables for apps,
| nothing running on the server, previews on the server by default.
*/

const BK_ACCESS = 'AKIAEXAMPLEKEY1234';
const BK_SECRET = 'bk-secret-value-never-shown-0123456789';

beforeEach(function (): void {
    Projects::useTestKek();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return str_ends_with($hostname, 'r2.cloudflarestorage.com') ? ['93.184.216.34'] : [];
        }
    });
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->actingAs($this->developer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'uploads'], ['name' => 'avatars', 'public' => true]],
    ])->assertRedirect();
    $this->storage = Service::query()->where('slug', 'storage')->sole();
    $this->instance = ServiceInstance::query()->where('service_id', $this->storage->id)->sole();
    $this->route = route('projects.services.storage.store', [$this->project, $this->production, $this->storage]);
    $this->external = [
        'provider' => 'r2',
        'endpoint' => 'https://acct.r2.cloudflarestorage.com',
        'region' => 'auto',
        'pathStyle' => true,
        'accessKeyId' => BK_ACCESS,
        'secretAccessKey' => BK_SECRET,
        'buckets' => [['name' => 'uploads', 'remote' => 'shop-uploads']],
        'copyFiles' => false,
    ];
});

function bkValue(Service $service, Environment $environment, string $key): ?string
{
    $row = Variable::query()->where('service_id', $service->id)->where('key', $key)
        ->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))->first();

    return $row === null ? null : resolve(VariableStore::class)->plaintext($service->project, $row);
}

test('the provider is listed read-only with the keys before anything is stored', function (): void {
    $answer = ['<Error><Code>InvalidAccessKeyId</Code></Error>', 403];
    Http::fake(static function () use (&$answer) {
        return Http::response($answer[0], $answer[1]);
    });

    $this->actingAs($this->viewer)->post($this->route, $this->external)->assertForbidden();
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertSessionHasErrors('accessKeyId');

    $answer = ['<Error><Code>NoSuchBucket</Code></Error>', 404];
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertSessionHasErrors('buckets');

    // https and public addresses only (docs/09 R5).
    $this->actingAs($this->developer)->post($this->route, [...$this->external, 'endpoint' => 'http://acct.r2.cloudflarestorage.com'])->assertSessionHasErrors('endpoint');
    $this->actingAs($this->developer)->post($this->route, [...$this->external, 'endpoint' => 'https://10.0.0.5'])->assertSessionHasErrors('endpoint');
    // Only instance owners may allow a private network.
    $this->actingAs($this->developer)->post($this->route, [...$this->external, 'allowPrivateNetwork' => true])->assertSessionHasErrors('allowPrivateNetwork');

    expect(BucketBacking::query()->count())->toBe(0);

    $answer = ['<ListBucketResult/>', 200];
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://acct.r2.cloudflarestorage.com/shop-uploads?')
        && str_contains($request->url(), 'list-type=2')
        && str_starts_with($request->header('Authorization')[0] ?? '', 'AWS4-HMAC-SHA256 Credential='.BK_ACCESS.'/'));
    Http::assertSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/avatars?'));
    Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), 'cloudflarestorage.com') && $request->method() !== 'GET');
});

test('keys are sealed, apps get the same variables pointing at the provider, and nothing runs on the server', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertRedirect()->assertSessionHasNoErrors();

    $backing = BucketBacking::query()->sole();

    expect($backing->status)->toBe(BucketBackingStatus::Active)
        ->and($backing->provider)->toBe(StorageProvider::R2)
        ->and($backing->buckets)->toBe(['avatars' => 'avatars', 'uploads' => 'shop-uploads'])
        ->and($backing->access_key_hint)->toBe('1234')
        ->and($backing->getRawOriginal('secret'))->not->toContain(BK_SECRET)->not->toContain(BK_ACCESS)
        ->and(resolve(SealedColumns::class)->revealJson($backing, 'secret'))->toBe(['accessKeyId' => BK_ACCESS, 'secretAccessKey' => BK_SECRET])
        ->and(json_encode($backing->toArray()))->not->toContain('secret":')
        ->and($this->instance->refresh()->storage_provider)->toBe(StorageProvider::R2)
        ->and(bkValue($this->storage, $this->production, 'S3_ENDPOINT'))->toBe('https://acct.r2.cloudflarestorage.com')
        ->and(bkValue($this->storage, $this->production, 'S3_REGION'))->toBe('auto')
        ->and(bkValue($this->storage, $this->production, 'S3_ACCESS_KEY_ID'))->toBe(BK_ACCESS)
        ->and(bkValue($this->storage, $this->production, 'S3_SECRET_ACCESS_KEY'))->toBe(BK_SECRET)
        ->and(bkValue($this->storage, $this->production, 'S3_FORCE_PATH_STYLE'))->toBe('true');

    $event = AuditEvent::query()->where('action', AuditAction::ServiceStorageMoved->value)->sole();
    expect(json_encode($event->meta))->not->toContain(BK_SECRET)->not->toContain(BK_ACCESS);

    // An app connected to it gets the provider through the same names.
    [$server, $keypair] = Projects::server($this->team);
    $server->forceFill(['daemon_features' => ['bucketService']])->save();
    $api = Projects::image($this->project, 'api');
    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $api->public_id, 'to' => $this->storage->public_id])->assertRedirect();

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $workloads = collect(Projects::nodeState($server->refresh())['workloads']);
    $env = Projects::openEnv($workloads->sole()['env']['sealed'], $keypair);

    expect($workloads)->toHaveCount(1)
        ->and(Placement::query()->where('service_instance_id', $this->instance->id)->exists())->toBeFalse()
        ->and($env['S3_ENDPOINT'])->toBe('https://acct.r2.cloudflarestorage.com')
        ->and($env['AWS_ENDPOINT_URL_S3'])->toBe('https://acct.r2.cloudflarestorage.com')
        ->and($env['S3_BUCKET'])->toBe('shop-uploads')
        ->and($env['AWS_ACCESS_KEY_ID'])->toBe(BK_ACCESS)
        ->and($env['AWS_SECRET_ACCESS_KEY'])->toBe(BK_SECRET)
        ->and($env['S3_REGION'])->toBe('auto');

    // Its settings page shows the provider, never a key.
    $this->actingAs($this->developer)->get(route('projects.services.show', [$this->project, $this->production, $this->storage, 'settings']))
        ->assertOk()
        ->assertDontSee(BK_SECRET, false)
        ->assertDontSee(BK_ACCESS, false)
        ->assertInertia(fn ($page) => $page
            ->where('panel.settings.storage.storage.label', 'Cloudflare R2')
            ->where('panel.settings.storage.backing.accessKeyHint', '1234')
            ->where('panel.settings.storage.backing.status', 'active'));

    // The canvas says where the files are; launchroom doesn't back them up.
    $node = collect(resolve(CanvasGraph::class)->for($this->production->refresh())['nodes'])->firstWhere('slug', 'storage');
    expect($node->status->reason)->toBe(NodeStatusReason::AtProvider)
        ->and($node->storage?->label)->toBe('Cloudflare R2');
});

test('previews get their own bucket on the server unless previews opted in', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertRedirect();

    $preview = fn (string $slug, string $subnet): Environment => Environment::query()->create([
        'team_id' => $this->team->id, 'project_id' => $this->project->id, 'name' => $slug, 'slug' => $slug,
        'kind' => EnvironmentKind::Preview, 'base_environment_id' => $this->production->id, 'network_subnet' => $subnet,
    ]);

    $first = $preview('pr-1', '10.231.40.0/24');
    resolve(CopyEnvironmentIntent::class)->handle($this->production, $first);
    $firstInstance = ServiceInstance::query()->where('environment_id', $first->id)->where('service_id', $this->storage->id)->sole();

    expect($firstInstance->storage_provider)->toBeNull()
        ->and(BucketBacking::query()->where('service_instance_id', $firstInstance->id)->exists())->toBeFalse()
        ->and(bkValue($this->storage, $first, 'S3_ENDPOINT'))->toBe('http://${{PRIVATE_HOST}}:7070')
        ->and(bkValue($this->storage, $first, 'S3_SECRET_ACCESS_KEY'))->toBe('${{ROOT_SECRET_KEY}}');

    // Never while production secrets must differ from preview: the keys would be the same.
    $update = route('projects.services.storage.update', [$this->project, $this->production, $this->storage]);
    $this->project->forceFill(['settings' => ['productionSecretsMustDiffer' => true]])->save();
    $this->actingAs($this->developer)->patch($update, ['previewsInherit' => true])->assertSessionHasErrors('previewsInherit');
    $this->project->forceFill(['settings' => ['productionSecretsMustDiffer' => false]])->save();

    // Opt in: previews write to the real bucket.
    $this->actingAs($this->viewer)->patch($update, ['previewsInherit' => true])->assertForbidden();
    $this->actingAs($this->developer)->patch($update, ['previewsInherit' => true])->assertSessionHasNoErrors();

    $second = $preview('pr-2', '10.231.41.0/24');
    resolve(CopyEnvironmentIntent::class)->handle($this->production, $second);
    $secondInstance = ServiceInstance::query()->where('environment_id', $second->id)->where('service_id', $this->storage->id)->sole();

    expect($secondInstance->storage_provider)->toBe(StorageProvider::R2)
        ->and(BucketBacking::query()->where('service_instance_id', $secondInstance->id)->sole()->previews_inherit)->toBeFalse()
        ->and(bkValue($this->storage, $second, 'S3_ENDPOINT'))->toBe('https://acct.r2.cloudflarestorage.com')
        ->and(bkValue($this->storage, $second, 'S3_SECRET_ACCESS_KEY'))->toBe(BK_SECRET);
});

test('the backing and its variables are never promoted', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    $this->actingAs($this->developer)->post($this->route, $this->external)->assertRedirect();

    $spec = resolve(CurrentEnvironmentSpec::class)->get($this->production->refresh());
    $snapshot = resolve(PromotionSnapshots::class)->of($this->project, $spec);
    $path = "services.{$this->storage->public_id}.variables.";

    expect($spec->service($this->storage->public_id)?->backing?->provider)->toBe(StorageProvider::R2)
        ->and($snapshot->entries[$path.'S3_ENDPOINT']->promotion)->toBe(PromotionClass::Never)
        ->and($snapshot->entries[$path.'S3_FORCE_PATH_STYLE']->promotion)->toBe(PromotionClass::Never);
});

test('moving to the provider copies the files first, and moving back copies them back before apps switch', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    [$server] = Projects::server($this->team);
    $server->forceFill(['daemon_features' => ['bucketService', 'objectCopy', 'dataTransfer', 'objectCopyBackings']])->save();
    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $this->actingAs($this->developer)->post($this->route, [...$this->external, 'copyFiles' => true])->assertRedirect()->assertSessionHasNoErrors();

    $backing = BucketBacking::query()->sole();
    $tasks = DaemonTask::query()->where('type', DaemonTaskType::ObjectCopy->value)->orderBy('id')->get();

    expect($backing->status)->toBe(BucketBackingStatus::Copying)
        ->and($tasks)->toHaveCount(2)
        ->and($tasks[0]->spec->source->kind)->toBe('workload')
        ->and($tasks[0]->spec->target->kind)->toBe('s3')
        ->and(json_encode($tasks[0]->spec))->not->toContain(BK_SECRET)
        ->and($this->instance->refresh()->storage_provider)->toBeNull()
        ->and(bkValue($this->storage, $this->production, 'S3_ENDPOINT'))->toBe('http://${{PRIVATE_HOST}}:7070');

    // A failed copy stops the move; a retry runs it again.
    $tasks[0]->forceFill(['status' => DaemonTaskStatus::Failed, 'error' => 'object copy: the provider answered 500'])->save();
    $tasks[1]->forceFill(['status' => DaemonTaskStatus::Succeeded])->save();
    resolve(AdvanceBucketBackings::class)->handle();

    expect($backing->refresh()->status)->toBe(BucketBackingStatus::CopyFailed)
        ->and($backing->error)->toContain('500');

    $this->actingAs($this->developer)->post(route('projects.services.storage.retry', [$this->project, $this->production, $this->storage]))->assertSessionHasNoErrors();
    DaemonTask::query()->whereIn('id', $backing->refresh()->copy_task_ids)->update(['status' => DaemonTaskStatus::Succeeded->value]);
    resolve(AdvanceBucketBackings::class)->handle();

    expect($backing->refresh()->status)->toBe(BucketBackingStatus::Active)
        ->and($this->instance->refresh()->storage_provider)->toBe(StorageProvider::R2)
        ->and(bkValue($this->storage, $this->production, 'S3_ENDPOINT'))->toBe('https://acct.r2.cloudflarestorage.com');

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());

    expect(Placement::query()->where('service_instance_id', $this->instance->id)->exists())->toBeFalse();

    // Back to the server with a copy: the bucket runs again first, apps keep the provider.
    $this->actingAs($this->developer)->delete(route('projects.services.storage.destroy', [$this->project, $this->production, $this->storage]), ['copyFiles' => true])->assertSessionHasNoErrors();

    expect($backing->refresh()->status)->toBe(BucketBackingStatus::Returning)
        ->and(bkValue($this->storage, $this->production, 'S3_ENDPOINT'))->toBe('https://acct.r2.cloudflarestorage.com');

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);
    resolve(AdvanceBucketBackings::class)->handle();

    $back = DaemonTask::query()->whereIn('id', $backing->refresh()->copy_task_ids)->get();
    expect($back)->toHaveCount(2)
        ->and($back[0]->spec->source->kind)->toBe('s3')
        ->and($back[0]->spec->target->workload)->toStartWith('wl_');

    DaemonTask::query()->whereIn('id', $backing->copy_task_ids)->update(['status' => DaemonTaskStatus::Succeeded->value]);
    resolve(AdvanceBucketBackings::class)->handle();

    expect(BucketBacking::query()->count())->toBe(0)
        ->and(bkValue($this->storage, $this->production, 'S3_ENDPOINT'))->toBe('http://${{PRIVATE_HOST}}:7070')
        ->and(bkValue($this->storage, $this->production, 'S3_ACCESS_KEY_ID'))->toBe('${{ROOT_ACCESS_KEY}}');
});

test('servers without the copy feature refuse cleanly and nothing is stored', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    [$server] = Projects::server($this->team);
    $server->forceFill(['daemon_features' => ['bucketService', 'objectCopy', 'dataTransfer']])->save();
    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $this->actingAs($this->developer)->post($this->route, [...$this->external, 'copyFiles' => true])->assertSessionHasErrors('copy');

    expect(BucketBacking::query()->count())->toBe(0)
        ->and($this->instance->refresh()->storage_provider)->toBeNull();
});

test('an app connects to a Bucket from the canvas and from the form that adds one', function (): void {
    $web = Projects::image($this->project, 'web');
    $preview = $this->actingAs($this->developer)
        ->getJson(route('projects.connections.preview', [$this->project, $this->production, 'from' => $web->public_id, 'to' => $this->storage->public_id]))
        ->assertOk()->assertJsonPath('error', null)->json('variables');
    expect($preview)->not->toBeEmpty();

    $this->actingAs($this->developer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'name' => 'media', 'kind' => 'bucket', 'buckets' => [['name' => 'media']], 'connectTo' => [$web->public_id],
    ])->assertRedirect()->assertSessionHasNoErrors();
    $media = Service::query()->where('slug', 'media')->sole();
    expect(Connection::query()->where('from_service_id', $web->id)->pluck('to_service_id')->all())->toBe([$media->id]);
});
