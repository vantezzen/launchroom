<?php

declare(strict_types=1);

use App\Actions\Deployments\SweepDeployments;
use App\Actions\Imports\AdvanceImportRuns;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceService;
use App\Data\Services\BucketSource;
use App\Enums\Buckets\StorageProvider;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\SourceServiceKind;
use App\Models\Buckets\BucketBacking;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Services\Imports\ImportPlans;
use App\Services\Variables\VariableStore;
use App\Support\Imports\SealedValues;
use Tests\Support\Backups;
use Tests\Support\ImportInventories;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;
use Tests\Support\VolumeServices;

/*
| An S3 bucket an app uses (D144, docs/25 §4.6): the project gets a Bucket
| service, the app's variables point at it, and once it runs launchroomd
| lists and copies the files with the source's keys sealed to the task.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

test('an app’s bucket is copied into the project’s Bucket service once it runs', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $server->forceFill(['daemon_features' => [...$server->daemon_features ?? [], DaemonFeature::ObjectCopy->value, DaemonFeature::BucketService->value]])->save();
    $values = new SealedValues;
    $source = new ImportInventories;
    $source->values = $values;
    $project = ImportInventories::project('prj-shop', 'Shop', services: [
        new SourceService(
            ref: 'svc-web',
            name: 'web',
            kind: SourceServiceKind::Image,
            image: new SourceImage('nginx@'.Projects::DIGEST),
            port: 80,
            variables: $source->variables([
                'S3_BUCKET' => 'shop-uploads', 'S3_ENDPOINT' => 'https://storage.railway.app', 'S3_REGION' => 'auto',
                'S3_ACCESS_KEY_ID' => 'tid_access', 'S3_SECRET_ACCESS_KEY' => 'tsec_secret',
            ]),
        ),
    ]);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();
    $items = ImportRunItem::query()->where('import_run_id', $run->id)->get()->keyBy(fn (ImportRunItem $item): string => $item->kind->value);
    expect($items->keys()->all())->toBe(['project', 'bucket'])
        ->and($items['bucket']->step)->toBe(ImportItemStep::ListFiles);

    $storage = Service::query()->where('slug', 'storage')->sole();
    $web = Service::query()->where('slug', 'web')->sole();
    expect($storage->source)->toBeInstanceOf(BucketSource::class)
        ->and($storage->source instanceof BucketSource ? $storage->source->names() : [])->toBe(['shop-uploads'])
        ->and(resolve(VariableStore::class)->plaintext($web->project, Variable::query()->where('service_id', $web->id)->where('key', 'S3_ENDPOINT')->sole()))->toBe('${{storage.S3_ENDPOINT}}');

    for ($i = 0; $i < 4; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        resolve(AdvanceImportRuns::class)->handle();
    }

    resolve(AdvanceImportRuns::class)->handle();
    $list = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    expect([$list->spec->mode, $list->spec->source->endpoint, $list->spec->source->bucket, $list->spec->source->region])->toBe(['inspect', 'https://storage.railway.app', 'shop-uploads', 'auto'])
        ->and([$list->spec->target?->port, $list->spec->target?->bucket, $list->spec->target?->accessKeyEnv, $list->spec->target?->createBucket])->toBe([7070, 'shop-uploads', 'ROOT_ACCESS_KEY', true])
        ->and(Backups::openTaskEnv((string) $list->spec->source->credentials?->sealed, $keypair)['env'])->toBe(['SOURCE_ACCESS_KEY_ID' => 'tid_access', 'SOURCE_SECRET_ACCESS_KEY' => 'tsec_secret'])
        ->and(json_encode($list->spec))->not->toContain('tsec_secret');

    VolumeServices::finish($server, $list, 'succeeded', ['objectCopy' => ['mode' => 'inspect', 'objects' => 12, 'bytes' => 4096, 'present' => 2, 'durationMs' => 20]]);
    resolve(AdvanceImportRuns::class)->handle();
    $copy = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    ImportRuns::fail($server, $copy, 'source: get object a.png: 403 AccessDenied');
    resolve(AdvanceImportRuns::class)->handle();

    $bucket = ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'bucket')->sole();
    expect($bucket->status)->toBe(ImportItemStatus::Failed)
        ->and($bucket->message)->toContain('what was copied stays');

    // Retry continues at the copy.
    $this->actingAs($owner)->post(route('imports.items.retry', [$run, $bucket]))->assertSessionHasNoErrors();
    resolve(AdvanceImportRuns::class)->handle();
    $copy = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    expect($copy->spec->mode)->toBe('copy');
    VolumeServices::finish($server, $copy, 'succeeded', ['objectCopy' => ['mode' => 'copy', 'objects' => 12, 'copied' => 10, 'present' => 2, 'copiedBytes' => 4000, 'durationMs' => 90]]);
    resolve(AdvanceImportRuns::class)->handle();

    expect($bucket->refresh()->status)->toBe(ImportItemStatus::Done)
        ->and($bucket->message)->toBe('12 files copied, 3.9 KB.')
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Finished);
});

test('an app’s bucket can stay at its provider: production uses it from there and nothing is copied (D150)', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $server->forceFill(['daemon_features' => [...$server->daemon_features ?? [], DaemonFeature::ObjectCopy->value, DaemonFeature::BucketService->value]])->save();
    $values = new SealedValues;
    $source = new ImportInventories;
    $source->values = $values;
    $project = ImportInventories::project('prj-shop', 'Shop', services: [
        new SourceService(
            ref: 'svc-web',
            name: 'web',
            kind: SourceServiceKind::Image,
            image: new SourceImage('nginx@'.Projects::DIGEST),
            port: 80,
            variables: $source->variables([
                'S3_BUCKET' => 'shop-uploads', 'S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com', 'S3_REGION' => 'auto',
                'S3_ACCESS_KEY_ID' => 'tid_access', 'S3_SECRET_ACCESS_KEY' => 'tsec_secret',
            ]),
        ),
    ]);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);
    $question = collect($run->plan->questions)->sole();
    $run->choices = new ImportChoices(answers: [new NeedsYouAnswer($question->id, NeedsYouChoice::UseAtProvider)]);
    $run->plan = resolve(ImportPlans::class)->plan($run, $run->choices)->plan;
    $run->save();

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();

    $storage = Service::query()->where('slug', 'storage')->sole();
    $instance = ServiceInstance::query()->where('service_id', $storage->id)->sole();
    $backing = BucketBacking::query()->sole();
    $endpoint = Variable::query()->where('service_id', $storage->id)->where('key', 'S3_ENDPOINT')->sole();

    expect($instance->storage_provider)->toBe(StorageProvider::R2)
        ->and($backing->buckets)->toBe(['shop-uploads' => 'shop-uploads'])
        ->and($backing->region)->toBe('auto')
        ->and(resolve(VariableStore::class)->plaintext($storage->project, $endpoint))->toBe('https://acct.r2.cloudflarestorage.com');

    for ($i = 0; $i < 4; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        resolve(AdvanceImportRuns::class)->handle();
    }

    $bucket = ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'bucket')->sole();
    expect($bucket->status)->toBe(ImportItemStatus::Done)
        ->and(DaemonTask::query()->where('type', DaemonTaskType::ObjectCopy->value)->exists())->toBeFalse()
        ->and(Placement::query()->where('service_instance_id', $instance->id)->exists())->toBeFalse();
});
