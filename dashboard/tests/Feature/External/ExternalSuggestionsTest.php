<?php

declare(strict_types=1);

use App\Actions\Environments\CopyEnvironmentIntent;
use App\Data\Variables\VariableTargetRow;
use App\Enums\AuditAction;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\AuditEvent;
use App\Models\Connection;
use App\Models\Environment;
use App\Models\Service;
use App\Models\Team;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\External\ExternalSuggestions;
use App\Services\Variables\VariableStore;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Tests\Support\Projects;

/*
| D162: outside services found in the apps' variables, and "Put on the
| canvas": the node, its connections and the apps' variables as references,
| per environment, as staged changes. Values never reach the browser.
*/

const SUG_LIVE = 'sk_live_51NeverShownAnywhere0000000000';
const SUG_TEST = 'sk_test_51StagingKeyNeverShown000000000';

beforeEach(function (): void {
    Projects::useTestKek();
    Http::fake(['api.stripe.com/*' => Http::response(['object' => 'balance'], 200)]);
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->api = Projects::image($this->project, 'api');
    $this->web = Projects::image($this->project, 'web');
});

/**
 * @param  list<Environment>  $environments
 */
function sugVar(Service $service, string $key, string $value, array $environments, VariableType $type = VariableType::Secret): Variable
{
    $store = resolve(VariableStore::class);

    return $store->write($service->project, fn (): Variable => $store->create($service->project, $service, $key, $value, $type, array_map(static fn (Environment $environment): VariableTargetRow => VariableTargetRow::environment($environment->id), $environments)));
}

function sugStaging(object $test): Environment
{
    $staging = Environment::query()->create(['team_id' => $test->team->id, 'project_id' => $test->project->id, 'name' => 'staging', 'slug' => 'staging', 'kind' => EnvironmentKind::Persistent, 'network_subnet' => '10.231.60.0/24']);
    resolve(CopyEnvironmentIntent::class)->handle($test->production, $staging);

    return $staging;
}

function sugPlain(Variable $row): string
{
    return resolve(VariableStore::class)->plaintext($row->project, $row->refresh());
}

test('the suggestions name the provider, the services and variables, never a value', function (): void {
    sugVar($this->api, 'STRIPE_SECRET_KEY', SUG_LIVE, [$this->production]);
    sugVar($this->web, 'STRIPE_SECRET', SUG_LIVE, [$this->production]);
    sugVar($this->api, 'SENTRY_DSN', 'https://abc@o1.ingest.de.sentry.io/42', [$this->production]);
    sugVar($this->api, 'APP_NAME', 'shop', [$this->production], VariableType::Config);

    $data = resolve(ExternalSuggestions::class)->data($this->project);
    $stripe = collect($data)->firstWhere('preset', 'stripe');

    expect(collect($data)->pluck('preset')->sort()->values()->all())->toBe(['sentry', 'stripe'])
        ->and(collect($stripe->services)->pluck('name')->all())->toBe(['api', 'web'])
        ->and(collect($stripe->services)->firstWhere('name', 'web')->keys)->toBe(['STRIPE_SECRET'])
        ->and($stripe->environments)->toBe(['production'])
        ->and(json_encode($data))->not->toContain('sk_live')->not->toContain('abc@o1');
});

test('two accounts in one environment are two suggestions', function (): void {
    sugVar($this->api, 'STRIPE_SECRET_KEY', SUG_LIVE, [$this->production]);
    sugVar($this->web, 'STRIPE_SECRET_KEY', 'sk_live_51AnotherAccount000000000000000', [$this->production]);

    expect(resolve(ExternalSuggestions::class)->data($this->project))->toHaveCount(2);
});

test('putting it on the canvas moves the values per environment into a node the apps reference', function (): void {
    $live = sugVar($this->api, 'STRIPE_SECRET_KEY', SUG_LIVE, [$this->production]);
    sugVar($this->web, 'STRIPE_SECRET', SUG_LIVE, [$this->production]);
    $staging = sugStaging($this);
    $stagingRow = Variable::query()->where('service_id', $this->api->id)->where('key', 'STRIPE_SECRET_KEY')->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $staging->id))->sole();
    resolve(VariableStore::class)->write($this->project, fn () => resolve(VariableStore::class)->updateValue($this->project, $stagingRow, SUG_TEST));
    // web has no Stripe key in staging: only api's moves there.
    Variable::query()->where('service_id', $this->web->id)->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $staging->id))->get()->each->delete();

    $suggestion = collect(resolve(ExternalSuggestions::class)->data($this->project))->firstWhere('preset', 'stripe');
    expect($suggestion->environments)->toBe(['production', 'staging']);

    $this->actingAs($this->viewer)->post(route('projects.external-suggestions.move', [$this->project, $this->production]), ['suggestion' => $suggestion->id])->assertForbidden();
    $this->actingAs($this->developer)->post(route('projects.external-suggestions.move', [$this->project, $this->production]), ['suggestion' => $suggestion->id])->assertRedirect()->assertSessionHasNoErrors();

    $node = Service::query()->where('project_id', $this->project->id)->where('kind', ServiceKind::External->value)->sole();
    $nodeValue = fn (Environment $environment, string $key): ?string => ($row = Variable::query()->where('service_id', $node->id)->where('key', $key)->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $environment->id))->first()) === null ? null : sugPlain($row);
    $appRow = fn (Service $service, Environment $environment, string $key): Variable => Variable::query()->where('service_id', $service->id)->whereNull('connection_id')->where('key', $key)->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $environment->id))->sole();

    expect($node->source->preset)->toBe('stripe')
        ->and($node->slug)->toBe('stripe')
        ->and($nodeValue($this->production, 'STRIPE_SECRET_KEY'))->toBe(SUG_LIVE)
        ->and($nodeValue($staging, 'STRIPE_SECRET_KEY'))->toBe(SUG_TEST)
        // Moved, not copied: the apps' rows are config references now, under the names they read.
        ->and(sugPlain($appRow($this->api, $this->production, 'STRIPE_SECRET_KEY')))->toBe('${{stripe.STRIPE_SECRET_KEY}}')
        ->and($appRow($this->api, $this->production, 'STRIPE_SECRET_KEY')->type)->toBe(VariableType::Config)
        ->and(sugPlain($appRow($this->web, $this->production, 'STRIPE_SECRET')))->toBe('${{stripe.STRIPE_SECRET_KEY}}')
        ->and(sugPlain($appRow($this->api, $staging, 'STRIPE_SECRET_KEY')))->toBe('${{stripe.STRIPE_SECRET_KEY}}')
        ->and(Variable::query()->whereKey($live->id)->exists())->toBeFalse()
        ->and(Connection::query()->where('to_service_id', $node->id)->count())->toBe(2)
        ->and(Connection::query()->where('to_service_id', $node->id)->where('from_service_id', $this->web->id)->sole()->style->value)->toBe('laravel');

    // The resolved value is the same as before, environment by environment.
    $spec = resolve(CurrentEnvironmentSpec::class)->get($staging);
    expect(collect($spec->service($this->api->public_id)?->variables ?? [])->pluck('key')->all())->toContain('STRIPE_SECRET_KEY');

    $event = AuditEvent::query()->where('action', AuditAction::ServiceExternalFromVariables->value)->sole();
    expect($event->meta['keys'])->toEqualCanonicalizing(['STRIPE_SECRET', 'STRIPE_SECRET_KEY'])
        ->and(json_encode($event->meta))->not->toContain('sk_live')
        ->and(resolve(ExternalSuggestions::class)->data($this->project))->toBe([]);
});

test('a row shared with an environment that doesn’t move keeps its value there', function (): void {
    $staging = sugStaging($this);
    // One row for both environments, but staging has no from address: Resend moves in production only.
    $key = sugVar($this->api, 'RESEND_API_KEY', 're_shared_key_0000000000000000', [$this->production, $staging]);
    sugVar($this->api, 'MAIL_FROM_ADDRESS', 'shop@example.com', [$this->production], VariableType::Config);
    Http::fake(['*' => Http::response([], 200)]);

    $suggestion = collect(resolve(ExternalSuggestions::class)->data($this->project))->firstWhere('preset', 'resend');
    expect($suggestion->environments)->toBe(['production'])
        ->and($suggestion->incomplete)->toBe(['staging (From address)']);

    $this->actingAs($this->developer)->post(route('projects.external-suggestions.move', [$this->project, $this->production]), ['suggestion' => $suggestion->id])->assertSessionHasNoErrors();

    $key->refresh()->load('targets');
    expect($key->targets->pluck('environment_id')->all())->toBe([$staging->id])
        ->and(sugPlain($key))->toBe('re_shared_key_0000000000000000');
});

test('a dismissed suggestion stays away, and a stale id is refused', function (): void {
    sugVar($this->api, 'STRIPE_SECRET_KEY', SUG_LIVE, [$this->production]);
    $id = resolve(ExternalSuggestions::class)->data($this->project)[0]->id;

    $this->actingAs($this->viewer)->post(route('projects.external-suggestions.dismiss', [$this->project, $this->production]), ['suggestion' => $id])->assertForbidden();
    $this->actingAs($this->developer)->post(route('projects.external-suggestions.dismiss', [$this->project, $this->production]), ['suggestion' => $id])->assertRedirect();

    expect(resolve(ExternalSuggestions::class)->data($this->project->refresh()))->toBe([]);

    $this->actingAs($this->developer)->post(route('projects.external-suggestions.move', [$this->project, $this->production]), ['suggestion' => 'stripe@svc_nope'])->assertSessionHasErrors('suggestion');
});
