<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedLiteral;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceTemplateVariable;
use App\Data\Imports\SourceUnsupported;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\NeedsYouWait;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\SourceBucketKind;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Services\Imports\Readers\Supabase\SupabaseApi;
use App\Services\Imports\Readers\Supabase\SupabaseReader;
use App\Services\Templates\TemplateCatalog;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlannerContext;
use App\Support\Imports\PlanResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.4: the Supabase reader against answers built from Supabase's
| Management API reference (tests/Fixtures/imports/supabase/README.md): a
| running project with legacy keys, SMTP, GitHub sign-in, a bucket and an
| Edge Function, a paused project, and the plan onto the Supabase template
| with its database restored after the first deploy.
*/

const SUPABASE_REF = 'qwkzrtbnvxlmhpjdfgsa';

const SUPABASE_SECRETS = ['dev-supabase-jwt-secret-4f8a2c91e7b3d605aa17c4e9b28f3d6c', 'Dev-supa-login-7c2e9f41', 'sb_publishable_Q3vX9kLm2NpR7tYw4ZbC1dE_6fGhJk8', 'supabase-test-token'];

function supabaseConnection(?string $scope = null): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Supabase, 'supabase-test-token', scope: $scope);
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function supabaseInventory(?Closure $setup = null): array
{
    $source = RecordedSource::supabase();

    if ($setup instanceof Closure) {
        $setup($source);
    }

    $values = new SealedValues;
    $result = resolve(SupabaseReader::class)->discover(supabaseConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function supabaseService(SourceInventory $inventory): SourceService
{
    return $inventory->projects[0]->environments[0]->services[0];
}

/**
 * @return array<string, SourceTemplateVariable>
 */
function supabaseOverrides(SourceService $service): array
{
    $byKey = [];

    foreach ($service->template->variables ?? [] as $variable) {
        $byKey[$variable->service.'.'.$variable->variable->key] = $variable;
    }

    return $byKey;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function supabaseContext(array $overrides = []): PlannerContext
{
    return ImportInventories::context([], ['templates' => ['supabase' => resolve(TemplateCatalog::class)->template('supabase')], ...$overrides]);
}

function supabasePlan(SourceInventory $inventory, SealedValues $values, ?PlannerContext $context = null, ?ImportChoices $choices = null): PlanResult
{
    return ImportPlanner::plan($inventory, $values, $choices ?? new ImportChoices, $context ?? supabaseContext());
}

it('is registered for Supabase', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Supabase))->toBeInstanceOf(SupabaseReader::class);
});

it('verifies a token and names its organization', function (): void {
    RecordedSource::supabase();

    $account = resolve(SupabaseReader::class)->verify(supabaseConnection());

    expect([$account->name, $account->scope, $account->scopes, $account->missing])->toBe(['Acme', null, ['Organization Acme'], []]);

    Http::assertSent(fn (Request $request): bool => $request->url() === SupabaseApi::BASE.'/v1/organizations' && $request->header('Authorization') === ['Bearer supabase-test-token']);
});

it('refuses a token Supabase doesn’t accept', function (): void {
    RecordedSource::supabase()->answer('/v1/organizations', fn () => Http::response(['message' => 'Unauthorized'], 401));

    expect(fn () => resolve(SupabaseReader::class)->verify(supabaseConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::Unauthorized);
        });
});

it('limits the reading to an organization or project the token reaches', function (): void {
    RecordedSource::supabase();

    expect(fn () => resolve(SupabaseReader::class)->verify(supabaseConnection('someone-else')))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope);
        });

    expect(resolve(SupabaseReader::class)->verify(supabaseConnection(SUPABASE_REF))->scope)->toBe(SUPABASE_REF);
});

it('reads a running project as the Supabase template and warns about a paused one', function (): void {
    [$inventory, $values] = supabaseInventory();

    expect($inventory->account)->toBe('Acme')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['acme-backend'])
        ->and($inventory->warnings)->toBe(['old-prototype isn’t running at Supabase (inactive). Restore it there first to import it.'])
        ->and($inventory->sourceHosts)->toBe(SupabaseReader::SOURCE_HOSTS);

    $service = supabaseService($inventory);
    $template = $service->template;

    expect([$service->ref, $service->kind, $template?->id, $template?->database, $template?->profile, $template?->dataBytes, $template?->dataVersion])
        ->toBe([SUPABASE_REF, SourceServiceKind::Template, 'supabase', 'db', 'supabase', 12582912, '17.4']);

    $overrides = supabaseOverrides($service);
    $value = fn (string $key): ?string => $values->reveal($overrides[$key]->variable->value ?? null);

    expect($value('kong.JWT_SECRET'))->toBe('dev-supabase-jwt-secret-4f8a2c91e7b3d605aa17c4e9b28f3d6c')
        ->and($value('kong.ANON_KEY'))->toStartWith('eyJ')
        ->and([$overrides['kong.ANON_KEY']->variable->secret, $overrides['kong.SERVICE_ROLE_KEY']->variable->secret])->toBe([false, true])
        ->and($value('auth.GOTRUE_SITE_URL'))->toBe('https://app.acme.example')
        ->and($value('auth.GOTRUE_URI_ALLOW_LIST'))->toBe('https://app.acme.example/**,http://localhost:3000/**')
        ->and($value('auth.GOTRUE_MAILER_AUTOCONFIRM'))->toBe('false')
        ->and($value('auth.GOTRUE_SMTP_HOST'))->toBe('smtp.acme.example')
        ->and($value('auth.GOTRUE_EXTERNAL_GITHUB_CLIENT_ID'))->toBe('Iv1.8a61f9b3a7aba766')
        ->and([$overrides['auth.GOTRUE_SMTP_PASS']->variable->readable, $overrides['auth.GOTRUE_EXTERNAL_GITHUB_SECRET']->variable->readable])->toBe([false, false])
        ->and($overrides['auth.GOTRUE_EXTERNAL_GITHUB_REDIRECT_URI']->expression)->toBe('${{kong.PUBLIC_URL}}/auth/v1/callback')
        ->and($value('rest.PGRST_DB_SCHEMAS'))->toBe('public,graphql_public')
        ->and($value('rest.PGRST_DB_MAX_ROWS'))->toBe('1000');

    expect(array_map(fn (SourceUnsupported $unsupported): string => $unsupported->detail, $service->unsupported))->toBe([
        'The Edge Functions send-welcome stay at Supabase: launchroom’s Supabase doesn’t run Edge Functions yet. Their secrets (RESEND_API_KEY) aren’t readable.',
    ])
        ->and($template?->notes)->toContain('Keeps the project’s JWT secret and its anon and service_role keys, so apps keep their keys and signed-in users stay signed in.');

    $access = $template?->data;
    expect([$access?->public, $access?->unlock, $access?->allowList])->toBe([true, DataUnlock::SupabaseNetworkRestrictions, null])
        ->and($values->reveal($access?->url))->toBe('postgresql://cli_login_postgres.'.SUPABASE_REF.':Dev-supa-login-7c2e9f41@aws-0-eu-central-1.pooler.supabase.com:5432/postgres?sslmode=require');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/cli/login-role') && $request->data() === ['read_only' => true]);
});

it('reads the Storage buckets for the object copy (D144)', function (): void {
    [$inventory] = supabaseInventory();
    $bucket = $inventory->projects[0]->environments[0]->buckets[0] ?? null;

    expect($inventory->projects[0]->environments[0]->buckets)->toHaveCount(1)
        ->and($bucket?->kind)->toBe(SourceBucketKind::Supabase)
        ->and([$bucket?->name, $bucket?->endpoint, $bucket?->path, $bucket?->region, $bucket?->bucket, $bucket?->public])
        ->toBe(['avatars', 'https://'.SUPABASE_REF.'.storage.supabase.co', '/storage/v1/s3', 'eu-central-1', 'avatars', false])
        ->and([$bucket?->objects, $bucket?->accessKey])->toBe([1, null])
        ->and($bucket?->publicUrl)->toBe('https://'.SUPABASE_REF.'.supabase.co/storage/v1/object/public/avatars/');
});

it('keeps no value in the inventory', function (): void {
    [$inventory, $values] = supabaseInventory();
    $json = $inventory->toJson();

    foreach (SUPABASE_SECRETS as $secret) {
        expect($json)->not->toContain($secret);
    }

    expect($json)->not->toContain('eyJhbGci')
        ->and(json_encode($values))->not->toContain('Dev-supa-login');
});

it('says the database login needs write access to Database', function (): void {
    RecordedSource::supabase()->answer('/v1/projects/'.SUPABASE_REF.'/cli/login-role', fn () => Http::response(['message' => 'Forbidden'], 403));

    expect(fn () => resolve(SupabaseReader::class)->discover(supabaseConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->missing[0]->scope ?? null])->toBe([SourceFailureReason::MissingScope, 'database']);
        });
});

it('gets new keys when the token can’t read the JWT secret', function (): void {
    [$inventory] = supabaseInventory(fn (RecordedSource $source): RecordedSource => $source->answer('/v1/projects/'.SUPABASE_REF.'/postgrest', fn () => Http::response(['message' => 'Forbidden'], 403)));
    $service = supabaseService($inventory);

    expect(array_keys(supabaseOverrides($service)))->not->toContain('kong.JWT_SECRET', 'kong.ANON_KEY', 'rest.PGRST_DB_SCHEMAS')
        ->and(implode(' ', $service->template->notes ?? []))->toContain('Gets a new JWT secret and new anon and service_role keys: the token can’t read the project’s JWT secret.');
});

it('plans the Supabase template with the project’s keys and settings and its data after the deploy', function (): void {
    [$inventory, $values] = supabaseInventory();
    $result = supabasePlan($inventory, $values);
    $plan = $result->plan;

    expect($plan->projects)->toHaveCount(1);
    $project = $plan->projects[0];
    $keys = array_map(fn (BlueprintService $service): string => $service->key, $project->blueprint->services);

    expect([$project->name, $keys])->toBe(['acme-backend', ['acme-backend', 'studio', 'auth', 'rest', 'realtime', 'storage', 'meta', 'db']])
        ->and($plan->services[0]->status)->toBe(PlannedServiceStatus::NeedsYou);

    $literal = fn (string $service, string $name): ?string => $result->values->reveal(array_find($project->literals, fn (PlannedLiteral $literal): bool => $literal->service === $service && $literal->kind === PlannedLiteral::VARIABLE && $literal->name === $name)?->valueRef);
    $variable = fn (string $service, string $key): ?BlueprintVariable => array_find(array_find($project->blueprint->services, fn (BlueprintService $s): bool => $s->key === $service)->variables ?? [], fn (BlueprintVariable $v): bool => $v->key === $key);

    expect($literal('acme-backend', 'JWT_SECRET'))->toBe('dev-supabase-jwt-secret-4f8a2c91e7b3d605aa17c4e9b28f3d6c')
        ->and($literal('acme-backend', 'ANON_KEY'))->toStartWith('eyJ')
        ->and([$variable('acme-backend', 'ANON_KEY')?->secret, $variable('acme-backend', 'SERVICE_ROLE_KEY')?->secret, $variable('acme-backend', 'ANON_KEY')?->value])->toBe([false, true, ''])
        ->and($literal('auth', 'GOTRUE_SITE_URL'))->toBe('https://app.acme.example')
        ->and($variable('auth', 'GOTRUE_EXTERNAL_GITHUB_REDIRECT_URI')?->value)->toBe('${{acme-backend.PUBLIC_URL}}/auth/v1/callback')
        ->and($variable('auth', 'GOTRUE_JWT_SECRET')?->value)->toBe('${{acme-backend.JWT_SECRET}}')
        ->and($literal('rest', 'PGRST_DB_SCHEMAS'))->toBe('public,graphql_public');

    $questions = array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->variable], $plan->questions);
    expect($questions)->toBe([[NeedsYouType::ValueUnknown, 'GOTRUE_SMTP_PASS'], [NeedsYouType::ValueUnknown, 'GOTRUE_EXTERNAL_GITHUB_SECRET'], [NeedsYouType::BucketKeys, null]]);

    // Storage's files go into the template's storage after the database, with keys the user pastes (D144).
    $bucket = $plan->buckets[0] ?? null;
    expect([$bucket?->kind, $bucket?->service, $bucket?->targetBucket, $bucket?->dataItem, $bucket?->publicVia, $bucket?->question])
        ->toBe([SourceBucketKind::Supabase, 'storage', 'avatars', 'data:'.SUPABASE_REF.':_', 'acme-backend', NeedsYouType::BucketKeys->value.':supabase:'.SUPABASE_REF.':avatars'])
        ->and($plan->question((string) $bucket?->question)?->wait)->toBe(NeedsYouWait::Copy);

    expect($plan->data)->toHaveCount(1);
    $data = $plan->data[0];
    expect([$data->service, $data->dumpEngine, $data->path, $data->profile, $data->afterDeploy(), $data->expectedBytes, $data->question])->toBe(['db', 'postgres', DataPath::Url, 'supabase', true, 12582912, null])
        ->and($result->values->reveal($data->urlRef))->toContain('cli_login_postgres.'.SUPABASE_REF);

    $notes = array_map(fn (BlueprintNote $note): string => $note->message, $project->blueprint->services[0]->notes);
    expect(implode("\n", $notes))->toContain('Keeps the project’s JWT secret')
        ->toContain('The Edge Functions send-welcome stay at Supabase')
        ->toContain('https://'.SUPABASE_REF.'.supabase.co');

    expect(json_encode($plan))->not->toContain('dev-supabase-jwt-secret')->not->toContain('eyJhbGci');
});

it('makes a template value config only while the value kept from the source has no credential in it', function (): void {
    [$inventory, $values] = supabaseInventory();
    $override = supabaseOverrides(supabaseService($inventory))['auth.GOTRUE_SITE_URL'];
    $override->variable->value = $values->seal('https://admin:hunter2-site@app.acme.example');

    $auth = array_find(supabasePlan($inventory, $values)->plan->projects[0]->blueprint->services, fn (BlueprintService $s): bool => $s->key === 'auth');
    $site = array_find($auth->variables ?? [], fn (BlueprintVariable $v): bool => $v->key === 'GOTRUE_SITE_URL');

    expect([$site?->value, $site?->secret])->toBe(['', true]);
});

it('asks to open the network restrictions to the servers, or start empty', function (): void {
    [$inventory, $values] = supabaseInventory(fn (RecordedSource $source): RecordedSource => $source->answer('/v1/projects/'.SUPABASE_REF.'/network-restrictions', fn () => Http::response(['entitlement' => 'allowed', 'config' => ['dbAllowedCidrs' => ['203.0.113.0/24']], 'status' => 'applied'])));
    $access = supabaseService($inventory)->template?->data;

    expect([$access?->public, $access?->allowList])->toBe([false, ['203.0.113.0/24']]);

    $closed = supabasePlan($inventory, $values, supabaseContext(['servers' => [new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'fra-1', 6000, 80_000, 'linux/amd64', publicIp: '198.51.100.7')]]))->plan;
    $question = array_find($closed->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase);

    expect([$question?->choices, $question?->unlock, $closed->data[0]->question])->toBe([[NeedsYouChoice::CheckAgain, NeedsYouChoice::StartEmpty], DataUnlock::SupabaseNetworkRestrictions, $question?->id]);

    $inside = supabasePlan($inventory, $values, supabaseContext(['servers' => [new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'fra-1', 6000, 80_000, 'linux/amd64', publicIp: '203.0.113.9')]]))->plan;
    expect([$inside->data[0]->path, $inside->data[0]->question])->toBe([DataPath::Url, null]);

    $empty = supabasePlan($inventory, $values, context: supabaseContext(['servers' => [new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'fra-1', 6000, 80_000, 'linux/amd64', publicIp: '198.51.100.7')]]), choices: new ImportChoices(answers: [new NeedsYouAnswer((string) $question?->id, NeedsYouChoice::StartEmpty)]))->plan;
    expect($empty->data[0]->path)->toBe(DataPath::Empty);
});

it('opens a fresh database login for a copy', function (): void {
    RecordedSource::supabase();

    expect(resolve(SupabaseReader::class)->openDatabaseLogin(supabaseConnection(), SUPABASE_REF))
        ->toBe('postgresql://cli_login_postgres.'.SUPABASE_REF.':Dev-supa-login-7c2e9f41@aws-0-eu-central-1.pooler.supabase.com:5432/postgres?sslmode=require');
});

it('can’t plan without the template', function (): void {
    [$inventory, $values] = supabaseInventory();
    $plan = supabasePlan($inventory, $values, ImportInventories::context([]))->plan;

    expect([$plan->projects, $plan->services[0]->status, $plan->services[0]->reason])->toBe([[], PlannedServiceStatus::CantImport, 'launchroom has no template for it.']);
});

it('tells an app of another platform that its Supabase project moves with its own import', function (): void {
    $source = new ImportInventories;
    $inventory = ImportInventories::inventory(ImportSourceKind::Vercel, [ImportInventories::project('prj-web', 'web', services: [
        $source->app('app-web', 'web', $source->variables(['NEXT_PUBLIC_SUPABASE_URL' => 'https://'.SUPABASE_REF.'.supabase.co', 'NEXT_PUBLIC_SUPABASE_ANON_KEY' => 'eyJanon'])),
    ])]);

    $plan = ImportPlanner::plan($inventory, $source->values, new ImportChoices, ImportInventories::context())->plan;
    $notes = array_map(fn (BlueprintNote $note): string => $note->message, $plan->projects[0]->notes);

    expect($notes)->toContain('web calls a Supabase project (NEXT_PUBLIC_SUPABASE_URL). It keeps using Supabase. To move it too, import the Supabase project, then connect web to it: launchroom’s Supabase provides NEXT_PUBLIC_SUPABASE_URL and the keys.');
});
