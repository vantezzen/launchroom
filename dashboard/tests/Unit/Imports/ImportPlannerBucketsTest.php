<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceService;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\SourceBucketKind;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintValidator;
use App\Support\Imports\BucketUrls;
use App\Support\Imports\EnvBuckets;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlanMaterializer;
use App\Support\Imports\PlanResult;
use Tests\Support\ImportInventories;

/*
| Object storage in imports (D144): buckets an app is configured for are
| copied into a Bucket service of its project and its variables point at
| it; without keys the user pastes them or keeps the files at the source.
*/

function pbPlan(ImportInventories $source, array $projects, ?ImportChoices $choices = null, ImportSourceKind $kind = ImportSourceKind::Railway): PlanResult
{
    return ImportPlanner::plan(ImportInventories::inventory($kind, $projects), $source->values, $choices ?? new ImportChoices, ImportInventories::context());
}

/** @return array<string, string> */
function pbVariables(PlanResult $result, PlannedProject $project, string $key): array
{
    $values = [];

    foreach (PlanMaterializer::blueprint($project, $result->values)->service($key)?->variables ?? [] as $variable) {
        $values[$variable->key] = $variable->value;
    }

    return $values;
}

test('S3 settings in variables are found, with the keys by ref', function (): void {
    $source = new ImportInventories;
    $variables = $source->variables([
        'BUCKET' => 'shop-uploads/avatars', 'ENDPOINT' => 'https://storage.railway.app', 'REGION' => 'auto',
        'ACCESS_KEY_ID' => 'tid_access', 'SECRET_ACCESS_KEY' => 'tsec_secret', 'NODE_ENV' => 'production',
    ]);
    [$found] = EnvBuckets::detect('svc-web', $variables, $source->values);

    expect($found['bucket']->kind)->toBe(SourceBucketKind::S3)
        ->and([$found['bucket']->endpoint, $found['bucket']->bucket, $found['bucket']->prefix, $found['bucket']->region])->toBe(['https://storage.railway.app', 'shop-uploads', 'avatars/', 'auto'])
        ->and($source->values->reveal($found['bucket']->accessKey))->toBe('tid_access')
        ->and($found['roles'])->toBe(['BUCKET' => 'bucket', 'ENDPOINT' => 'endpoint', 'ACCESS_KEY_ID' => 'access', 'SECRET_ACCESS_KEY' => 'secret', 'REGION' => 'region']);

    // Bare names without keys mean nothing; an endpoint with an API path keeps it.
    expect(EnvBuckets::detect('svc', $source->variables(['BUCKET' => 'x', 'ENDPOINT' => 'https://e.example']), $source->values))->toBe([])
        ->and(EnvBuckets::detect('svc', $source->variables(['S3_BUCKET' => 'b', 'S3_ENDPOINT' => 'https://abc.supabase.co/storage/v1/s3']), $source->values)[0]['bucket']->path)->toBe('/storage/v1/s3')
        ->and(EnvBuckets::detect('svc', $source->variables(['S3_BUCKET' => 'b', 'S3_ENDPOINT' => 'ftp://x']), $source->values))->toBe([])
        ->and(EnvBuckets::detect('svc', $source->variables(['AWS_S3_BUCKET' => 'b', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 's', 'AWS_REGION' => 'eu-west-1']), $source->values)[0]['bucket']->endpoint)
        ->toBe('https://s3.eu-west-1.amazonaws.com')
        ->and(EnvBuckets::targetName('Avatars_2024'))->toBe('avatars-2024')
        ->and(EnvBuckets::targetName('x'))->toBe('x00');
});

test('a Vercel Blob token makes a by-URL copy of its public files', function (): void {
    $source = new ImportInventories;
    [$found] = EnvBuckets::detect('web', $source->variables(['BLOB_READ_WRITE_TOKEN' => 'vercel_blob_rw_AbC123xyz9_secretpart']), $source->values);

    expect($found['bucket']->kind)->toBe(SourceBucketKind::Urls)
        ->and($found['bucket']->urlPrefixes)->toBe(['https://abc123xyz9.public.blob.vercel-storage.com/']);
});

test('an app’s S3 bucket is copied into a Bucket service and its variables point at it', function (): void {
    $source = new ImportInventories;
    $result = pbPlan($source, [ImportInventories::project('prj-shop', 'Shop', services: [
        $source->app('svc-web', 'web', $source->variables([
            'S3_BUCKET' => 'shop-uploads', 'S3_ENDPOINT' => 'https://storage.railway.app', 'S3_REGION' => 'auto',
            'S3_ACCESS_KEY_ID' => 'tid_access', 'S3_SECRET_ACCESS_KEY' => 'tsec_secret', 'APP_NAME' => 'shop',
        ])),
    ])]);
    $plan = $result->plan;
    $project = $plan->projects[0];
    $storage = $project->blueprint->service('storage');

    expect($storage)->toBeInstanceOf(BlueprintService::class)
        ->and($storage?->kind)->toBe(ServiceKind::Bucket)
        ->and(array_map(fn ($bucket): string => $bucket->name, $storage->buckets ?? []))->toBe(['shop-uploads'])
        ->and(BlueprintValidator::errors($project->blueprint))->toBe([])
        // Where the files live is a choice with a default: copy them (D150).
        ->and(array_map(fn (NeedsYouQuestion $question): NeedsYouType => $question->type, $plan->questions))->toBe([NeedsYouType::BucketHome])
        ->and($plan->questions[0]->choice())->toBe(NeedsYouChoice::Copy)
        ->and($plan->canStart())->toBeTrue()
        ->and($plan->buckets[0]->atProvider)->toBeFalse()
        ->and($plan->buckets)->toHaveCount(1)
        ->and($plan->buckets[0]->service)->toBe('storage')
        ->and($plan->buckets[0]->targetBucket)->toBe('shop-uploads')
        ->and($source->values->reveal($plan->buckets[0]->from->secretKey))->toBe('tsec_secret')
        ->and(pbVariables($result, $project, 'web'))->toBe([
            'S3_BUCKET' => 'shop-uploads',
            'S3_ENDPOINT' => '${{storage.S3_ENDPOINT}}',
            'S3_REGION' => '${{storage.S3_REGION}}',
            'S3_ACCESS_KEY_ID' => '${{storage.S3_ACCESS_KEY_ID}}',
            'S3_SECRET_ACCESS_KEY' => '${{storage.S3_SECRET_ACCESS_KEY}}',
            'APP_NAME' => 'shop',
        ])
        ->and(BucketUrls::oldPrefixes($plan->buckets[0]))->toBe(['https://storage.railway.app/shop-uploads/', 'https://shop-uploads.storage.railway.app/']);
});

test('without keys it asks for them, and keeping the files there leaves the app as it was', function (): void {
    $source = new ImportInventories;
    $app = $source->app('svc-web', 'web', [
        ...$source->variables(['AWS_S3_BUCKET' => 'media', 'AWS_REGION' => 'eu-west-1', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE']),
        ...$source->variables(['AWS_SECRET_ACCESS_KEY' => 'unused'], secret: true),
    ]);
    // The secret isn't handed out.
    $app->variables[3]->readable = false;
    $app->variables[3]->value = null;
    $projects = [ImportInventories::project('prj-shop', 'Shop', services: [$app])];

    // Without readable keys nothing is detected as a copyable bucket of AWS (no endpoint, no keys): it stays.
    $plan = pbPlan($source, $projects)->plan;
    expect($plan->buckets)->toBe([]);

    $source = new ImportInventories;
    $projects = [ImportInventories::project('prj-shop', 'Shop', services: [
        $source->app('svc-web', 'web', $source->variables(['S3_BUCKET' => 'media', 'S3_ENDPOINT' => 'https://r2.example.com'])),
    ])];
    $plan = pbPlan($source, $projects)->plan;
    $question = $plan->question(NeedsYouType::BucketKeys->value.':'.EnvBuckets::ref('https://r2.example.com', 'media'));

    expect($question?->choices)->toBe([NeedsYouChoice::ProvideKeys, NeedsYouChoice::KeepAtSource])
        ->and($plan->buckets[0]->question)->toBe($question?->id)
        ->and($plan->canStart())->toBeTrue();

    $kept = pbPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer((string) $question?->id, NeedsYouChoice::KeepAtSource)]));
    expect($kept->plan->buckets)->toBe([])
        ->and($kept->plan->projects[0]->blueprint->service('storage'))->toBeNull()
        ->and(pbVariables($kept, $kept->plan->projects[0], 'web'))->toBe(['S3_BUCKET' => 'media', 'S3_ENDPOINT' => 'https://r2.example.com']);
});

test('blob files are copied from the links in the imported database, and stay without one', function (): void {
    $source = new ImportInventories;
    $web = fn (ImportInventories $source): SourceService => $source->app('svc-web', 'web', $source->variables([
        'BLOB_READ_WRITE_TOKEN' => 'vercel_blob_rw_StoreAbc123_secret',
        'DATABASE_URL' => 'postgresql://postgres:source-db-password@db-host:5432/app',
    ]));
    $plan = pbPlan($source, [ImportInventories::project('prj-shop', 'Shop', services: [$web($source)], databases: [
        $source->postgres('db', 'postgres', ['db-host'], url: 'postgresql://postgres:source-db-password@203.0.113.9:5432/app'),
    ])], kind: ImportSourceKind::Vercel)->plan;

    expect($plan->buckets)->toHaveCount(1)
        ->and($plan->buckets[0]->kind)->toBe(SourceBucketKind::Urls)
        ->and($plan->buckets[0]->dataItem)->toBe($plan->data[0]->key)
        ->and($plan->projects[0]->blueprint->service('storage')?->buckets[0]->name ?? null)->toBe('vercel-blob');

    $source = new ImportInventories;
    $plan = pbPlan($source, [ImportInventories::project('prj-shop', 'Shop', services: [$web($source)])], kind: ImportSourceKind::Vercel)->plan;

    expect($plan->buckets)->toBe([])
        ->and(array_map(fn (BlueprintNote $note): string => $note->message, $plan->projects[0]->notes))->toContain('The Vercel Blob files stay at Vercel: launchroom copies them from the links in the project’s database, and none is imported with it.');
});

test('an S3 bucket can stay at its provider: the Bucket service uses it from there in production', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('prj-shop', 'Shop', services: [
        $source->app('svc-web', 'web', $source->variables([
            'S3_BUCKET' => 'shop-uploads', 'S3_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com', 'S3_REGION' => 'auto',
            'S3_ACCESS_KEY_ID' => 'tid_access', 'S3_SECRET_ACCESS_KEY' => 'tsec_secret',
        ])),
    ])];
    $question = NeedsYouType::BucketHome->value.':'.EnvBuckets::ref('https://acct.r2.cloudflarestorage.com', 'shop-uploads');
    $result = pbPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer($question, NeedsYouChoice::UseAtProvider)]));
    $plan = $result->plan;

    expect($plan->question($question)?->choices)->toBe([NeedsYouChoice::Copy, NeedsYouChoice::UseAtProvider])
        ->and($plan->buckets)->toHaveCount(1)
        ->and($plan->buckets[0]->atProvider)->toBeTrue()
        ->and($plan->buckets[0]->targetBucket)->toBe('shop-uploads')
        ->and(ImportPlanner::providerEndpoint($plan->buckets[0]->from))->toBe('https://acct.r2.cloudflarestorage.com')
        ->and($plan->projects[0]->blueprint->service('storage')?->kind)->toBe(ServiceKind::Bucket)
        ->and(pbVariables($result, $plan->projects[0], 'web')['S3_ENDPOINT'])->toBe('${{storage.S3_ENDPOINT}}')
        ->and(collect($plan->projects[0]->notes)->contains(fn (BlueprintNote $note): bool => str_contains($note->message, 'previews get their own bucket')))->toBeTrue();

    // A bucket under a prefix, or with an S3 API under a path, is copied.
    $prefixed = new ImportInventories;
    $plan = pbPlan($prefixed, [ImportInventories::project('prj-shop', 'Shop', services: [
        $prefixed->app('svc-web', 'web', $prefixed->variables([
            'BUCKET' => 'shop-uploads/avatars', 'ENDPOINT' => 'https://acct.r2.cloudflarestorage.com', 'ACCESS_KEY_ID' => 'a', 'SECRET_ACCESS_KEY' => 'b',
        ])),
    ])])->plan;
    expect(array_map(fn (NeedsYouQuestion $question): NeedsYouType => $question->type, $plan->questions))->toBe([]);
});
