<?php

declare(strict_types=1);

use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceVariable;
use App\Enums\ApiAbility;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Imports\ImportVault;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\FakeSourceReader;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;

/*
| Imports through the public API (D134, docs/16 §2.2): the opt-in
| `projects:import` ability on top of the import permission (owners and
| admins), team-wide only, the dashboard's Actions behind every endpoint,
| and no token or value ever in an answer.
*/

beforeEach(fn () => Projects::useTestKek());

const IAPI_TOKEN = 'vercel-access-token-0123456789';

/** @return list<ApiAbility> */
function iapiAbilities(): array
{
    return [ApiAbility::Read, ApiAbility::ProjectsImport];
}

function iapiReader(ImportSourceKind $kind = ImportSourceKind::Vercel): FakeSourceReader
{
    return FakeSourceReader::install(new FakeSourceReader(
        new SourceAccount('acme', 'team_1'),
        static fn (SealedValues $values): DiscoveryResult => DiscoveryResult::complete(new SourceInventory($kind, 'acme', '2026-12-05T10:00:00+00:00', [ImportRuns::shop($values)])),
        $kind,
    ));
}

test('connecting through the API checks and seals the token, reads the source and never answers the token', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $reader = iapiReader();
    $plain = Api::token($owner, $team, iapiAbilities());

    $response = Api::call('POST', 'import-sources', $plain, ['kind' => 'vercel', 'token' => IAPI_TOKEN, 'scope' => 'acme'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'planning')
        ->assertJsonPath('data.finished', false)
        ->assertJsonPath('data.sourceKind', 'vercel')
        ->assertJsonPath('data.source.account', 'acme');

    $run = ImportRun::query()->sole();
    $source = ImportSource::query()->sole();

    expect($response->getContent())->not->toContain(IAPI_TOKEN)
        ->and($response->json('data.id'))->toBe($run->public_id)
        ->and($response->json('data.url'))->toBe(route('imports.show', $run))
        ->and($reader->tokens)->toBe([IAPI_TOKEN, IAPI_TOKEN])
        ->and($source->scope)->toBe('team_1')
        ->and(resolve(ImportVault::class)->connection($source)->token)->toBe(IAPI_TOKEN)
        ->and(json_encode(DB::table('import_sources')->get()))->not->toContain(IAPI_TOKEN)
        ->and(json_encode(DB::table('api_idempotency_keys')->get()))->not->toContain(IAPI_TOKEN)
        ->and(AuditEvent::query()->where('action', 'import.source_connected')->sole()->meta['via_token'] ?? null)->toStartWith('tok_');

    Api::get('import-sources', $plain)->assertOk()->assertJsonPath('data.0.id', $source->public_id)->assertJsonPath('data.0.keep', false);
    Api::get('import-runs', $plain)->assertOk()->assertJsonPath('data.0.id', $run->public_id)->assertJsonPath('data.0.status', 'planning');
});

test('the scope sent with a token reaches the reader, and a failed check is a field error', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $plain = Api::token($owner, $team, iapiAbilities());
    $reader = FakeSourceReader::install(new FakeSourceReader(
        new SourceAccount('acme', missing: [new MissingScope('team', 'Create the token with your account or that team as its scope.')]),
        static fn (SealedValues $values): DiscoveryResult => DiscoveryResult::complete(new SourceInventory(ImportSourceKind::Vercel, 'acme', '2026-12-05T10:00:00+00:00')),
        ImportSourceKind::Vercel,
    ));

    $refused = Api::call('POST', 'import-sources', $plain, ['kind' => 'vercel', 'token' => IAPI_TOKEN])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    expect($refused->json('error.fields')['scopes.0'] ?? null)->toBe(['team: Create the token with your account or that team as its scope.']);

    Api::call('POST', 'import-sources', $plain, ['kind' => 'vercel', 'token' => IAPI_TOKEN, 'scope' => 'bad scope;'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    expect(ImportSource::query()->exists())->toBeFalse()
        ->and($reader->tokens)->toBe([IAPI_TOKEN]);
});

test('the run, its inventory and its plan carry keys and flags, never values', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->services[0]->variables[] = new SourceVariable('STRIPE_KEY', readable: false, secret: true);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);
    $plain = Api::token($owner, $team, iapiAbilities());

    $show = Api::get("import-runs/{$run->public_id}", $plain)->assertOk()
        ->assertJsonPath('data.status', 'planning')
        ->assertJsonPath('data.discovery', null)
        ->assertJsonPath('data.progress', null)
        ->assertJsonPath('data.projects', []);

    $inventory = Api::get("import-runs/{$run->public_id}/inventory", $plain)->assertOk()
        ->assertJsonPath('data.projects.0.ref', 'prj-shop')
        ->assertJsonPath('data.projects.0.chosen', true)
        ->assertJsonPath('data.projects.0.environments.0.production', true)
        ->assertJsonPath('data.projects.0.environments.0.services.0.domains', ['shop.example.com'])
        ->assertJsonPath('data.projects.0.environments.0.databases.0.engine', 'postgres')
        ->assertJsonPath('data.projects.0.environments.0.databases.0.reachable', true);

    $keys = array_column($inventory->json('data.projects.0.environments.0.services.0.variables'), 'readable', 'key');

    expect($keys)->toBe(['DATABASE_URL' => true, 'API_KEY' => true, 'STRIPE_KEY' => false]);

    $plan = Api::get("import-runs/{$run->public_id}/plan", $plain)->assertOk()
        ->assertJsonPath('data.canStart', true)
        ->assertJsonPath('data.stats.projects', 1)
        ->assertJsonPath('data.projects.0.name', 'Shop')
        ->assertJsonPath('data.projects.0.fits', true);

    expect(collect($plan->json('data.items'))->pluck('ref')->sort()->values()->all())->toBe(['app-web', 'db-shop'])
        ->and(collect($plan->json('data.questions'))->pluck('id'))->toContain('value_unknown:app-web:STRIPE_KEY')
        ->and(collect($plan->json('data.projects.0.services'))->pluck('kind')->all())->toContain('database')
        // A map even when empty: the CLI decodes it into map[string]string.
        ->and($plan->getContent())->toContain('"names":{}');

    foreach ([$show, $inventory, $plan] as $response) {
        expect($response->getContent())->not->toContain(ImportRuns::SECRET)->not->toContain('source-db-password');
    }
});

test('choices and answers recompute the plan; a pasted value is sealed and never echoed', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->services[0]->variables[] = new SourceVariable('STRIPE_KEY', readable: false, secret: true);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);
    $plain = Api::token($owner, $team, iapiAbilities());

    Api::call('PUT', "import-runs/{$run->public_id}/choices", $plain, ['everything' => false, 'projects' => []])
        ->assertOk()
        ->assertJsonPath('data.canStart', false)
        ->assertJsonPath('data.startBlocked', 'Choose at least one project to import.')
        ->assertJsonPath('data.projects', []);

    Api::call('PUT', "import-runs/{$run->public_id}/choices", $plain, ['everything' => true, 'names' => ['prj-shop' => 'Renamed']])
        ->assertOk()
        ->assertJsonPath('data.projects.0.name', 'Renamed');

    $answered = Api::call('POST', "import-runs/{$run->public_id}/answers", $plain, ['questionId' => 'value_unknown:app-web:STRIPE_KEY', 'choice' => 'provide_value', 'value' => 'sk_pasted_over_the_api'])
        ->assertOk();

    Api::call('POST', "import-runs/{$run->public_id}/answers", $plain, ['questionId' => 'nope:x', 'choice' => 'leave'])
        ->assertStatus(422)
        ->assertJsonPath('error.fields.questionId.0', 'This question isn’t open anymore. Reload the page.');

    $question = collect($answered->json('data.questions'))->firstWhere('id', 'value_unknown:app-web:STRIPE_KEY');

    expect($question['answer']['choice'])->toBe('provide_value')
        ->and($question['answer']['valueRef'])->toStartWith('v')
        ->and($answered->getContent())->not->toContain('sk_pasted_over_the_api')
        ->and(json_encode(DB::table('import_runs')->get()))->not->toContain('sk_pasted_over_the_api')
        ->and(json_encode(DB::table('api_idempotency_keys')->get()))->not->toContain('sk_pasted_over_the_api')
        ->and(json_encode(DB::table('audit_events')->get()))->not->toContain('sk_pasted_over_the_api');
});

test('start, follow the rows, skip a database and cancel', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);
    $plain = Api::token($owner, $team, iapiAbilities());

    Api::call('POST', "import-runs/{$run->public_id}/start", $plain)
        ->assertOk()
        ->assertJsonPath('data.status', 'running')
        ->assertJsonPath('data.progress.projectsTotal', 1)
        ->assertJsonPath('data.projects.0.name', 'Shop')
        ->assertJsonPath('data.projects.0.project.kind', 'project');

    $database = ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'database')->sole();

    Api::call('POST', "import-runs/{$run->public_id}/items/{$database->public_id}/skip", $plain, ['confirmed' => false])
        ->assertStatus(422);
    Api::call('POST', "import-runs/{$run->public_id}/items/{$database->public_id}/skip", $plain, ['confirmed' => true])
        ->assertOk()
        ->assertJsonPath('data.projects.0.databases.0.status', 'skipped');

    Api::get("import-runs/{$run->public_id}/cutover", $plain)->assertOk()->assertJsonPath('data.run', $run->public_id)->assertJsonPath('data.hints', []);

    Api::call('POST', "import-runs/{$run->public_id}/cancel", $plain)
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.finished', true);

    expect(AuditEvent::query()->where('action', 'import.started')->sole()->meta['via_token'] ?? null)->toStartWith('tok_');
});

test('an item of another run, and runs and sources of another team, are 404', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);
    [$other, , , $stranger] = ImportRuns::team();
    $foreign = ImportRuns::planning($other, $stranger);
    $plain = Api::token($owner, $team, iapiAbilities());

    Api::get("import-runs/{$foreign->public_id}", $plain)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    Api::call('DELETE', 'import-sources/'.ImportSource::query()->where('team_id', $other->id)->sole()->public_id, $plain)->assertNotFound();

    Api::call('POST', "import-runs/{$run->public_id}/start", $plain)->assertOk();
    Api::call('POST', "import-runs/{$foreign->public_id}/start", Api::token($stranger, $other, iapiAbilities()))->assertOk();
    $item = ImportRunItem::query()->where('import_run_id', $foreign->id)->firstOrFail();

    Api::call('POST', "import-runs/{$run->public_id}/items/{$item->public_id}/retry", $plain)->assertNotFound();
});

test('without projects:import, below an admin, or with a scoped token the import endpoints refuse', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);

    // Every other ability, still no imports (Full access includes it, see FullAccessTokensTest).
    $without = array_values(array_filter(ApiAbility::cases(), static fn (ApiAbility $ability): bool => $ability !== ApiAbility::ProjectsImport));
    Api::get("import-runs/{$run->public_id}", Api::rawToken($owner, $team, array_map(static fn (ApiAbility $a): string => $a->value, $without)))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'missing_ability')
        ->assertJsonPath('error.ability', 'projects:import');

    // A developer's role has no projects.import, whatever the token says.
    $developer = memberOf($team, TeamRole::Developer);
    Api::get("import-runs/{$run->public_id}", Api::rawToken($developer, $team, ['read', 'projects:import']))->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    Api::get('import-runs', Api::rawToken($developer, $team, ['read', 'projects:import']))->assertForbidden();

    // An admin may.
    Api::get("import-runs/{$run->public_id}", Api::rawToken(memberOf($team, TeamRole::Admin), $team, ['read', 'projects:import']))->assertOk();

    // A project-scoped token stays out: imports create projects team-wide.
    $scoped = Api::rawToken($owner, $team, ['read', 'projects:import']);
    ApiToken::query()->latest('id')->firstOrFail()->forceFill(['project_id' => Projects::create($team, 'scoped')->id])->save();
    Api::get('import-runs', $scoped)->assertForbidden()->assertJsonPath('error.code', 'token_scope');
});

test('the platform list says which sources have a reader and where each token is', function (): void {
    [$team, , , $owner] = ImportRuns::team();

    $response = Api::get('import-platforms', Api::token($owner, $team, iapiAbilities()))->assertOk();
    $options = collect($response->json('data'))->keyBy('kind');

    expect($options['heroku']['available'])->toBeTrue()
        ->and($options['heroku']['tokenCommand'])->toBe('heroku authorizations:create --scope read-protected --description launchroom')
        ->and($options['vercel']['scopeLabel'])->toBe('Team')
        ->and($options['render']['tokenNote'])->toContain('Read only')
        ->and($options['netlify']['docs'])->toBe('migrate/from-another-platform#netlify')
        ->and($options['caprover']['codeLabel'])->toBe('Two-factor code')
        ->and($options['portainer']['available'])->toBeTrue()
        ->and($options['fly']['tokenCommand'])->toBe('fly tokens create readonly')
        ->and($options['docker_host']['available'])->toBeFalse();
});

test('Full access tokens of owners include projects:import; a developer\'s do not', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $full = Api::rawToken($owner, $team, ['read'], fullAccess: true);

    Api::get('me', $full)->assertOk()->assertJsonPath('data.token.fullAccess', true);
    expect(Api::get('me', $full)->json('data.token.abilities'))->toContain('projects:import');
    Api::get('import-runs', $full)->assertOk();

    $developer = Api::rawToken(memberOf($team, TeamRole::Developer), $team, ['read'], fullAccess: true);
    expect(Api::get('me', $developer)->json('data.token.abilities'))->not->toContain('projects:import');
    Api::get('import-runs', $developer)->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
});

test('another team cannot see a run through its own token', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);
    $stranger = Team::factory()->create();

    Api::get("import-runs/{$run->public_id}", Api::token(memberOf($stranger, TeamRole::Owner), $stranger, iapiAbilities()))->assertNotFound();
    expect($run->refresh()->status)->toBe(ImportRunStatus::Planning);
});
