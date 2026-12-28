<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Contracts\SmtpProbe;
use App\Data\Variables\VariableTargetRow;
use App\Enums\EnvironmentKind;
use App\Enums\External\ExternalCheckState;
use App\Enums\External\SmtpProbeOutcome;
use App\Enums\Permission;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\Environment;
use App\Models\Membership;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Models\Variable;
use App\Queries\External\ExternalSuggestions;
use App\Services\Http\ResolvedTarget;
use App\Services\Variables\VariableStore;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Tests\Support\Projects;

/*
| An external service never makes a stored secret readable (docs/09 R9, R60):
| not by the type its preset gives a field, not in a row built from it, and
| not by logging in with it at a server someone else entered.
*/

const ES_SECRET = 'production-admin-token-0123456789';

beforeEach(function (): void {
    Projects::useTestKek();
    Http::fake(['*' => Http::response(['object' => 'balance'], 200)]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return ['93.184.216.34'];
        }
    });
    $this->probe = new class implements SmtpProbe
    {
        /** @var list<array{string, string, string}> host, username, password */
        public array $logins = [];

        public function probe(ResolvedTarget $target, bool $implicitTls, string $username, string $password): SmtpProbeOutcome
        {
            $this->logins[] = [$target->host, $username, $password];

            return $username === '' ? SmtpProbeOutcome::Reachable : SmtpProbeOutcome::Accepted;
        }
    };
    app()->instance(SmtpProbe::class, $this->probe);
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->api = Projects::image($this->project, 'api');
});

/** @param  list<Environment>  $environments */
function esVar(object $test, string $key, string $value, VariableType $type = VariableType::Secret, array $environments = []): Variable
{
    $store = resolve(VariableStore::class);
    $targets = array_map(static fn (Environment $environment): VariableTargetRow => VariableTargetRow::environment($environment->id), $environments === [] ? [$test->production] : $environments);

    return $store->write($test->project, fn (): Variable => $store->create($test->project, $test->api, $key, $value, $type, $targets));
}

function esPatch(object $test, User $user, Variable $row, array $change): void
{
    $test->actingAs($user)->patchJson(route('variables.update', ['project' => $test->project->public_id, 'environment' => $test->production->public_id, 'variable' => $row->public_id]), $change)->assertSuccessful();
}

function esMove(object $test, User $user, string $preset): Service
{
    $suggestion = collect(resolve(ExternalSuggestions::class)->data($test->project))->firstWhere('preset', $preset);
    $test->actingAs($user)->post(route('projects.external-suggestions.move', [$test->project, $test->production]), ['suggestion' => $suggestion->id])->assertRedirect()->assertSessionHasNoErrors();

    return Service::query()->where('project_id', $test->project->id)->where('kind', ServiceKind::External->value)->sole();
}

function esRow(Service $service, string $key, ?Environment $environment = null): Variable
{
    return Variable::query()->where('service_id', $service->id)->whereNull('connection_id')->where('key', $key)
        ->when($environment instanceof Environment, fn ($query) => $query->whereHas('targets', fn (Builder $query) => $query->where('environment_id', $environment->id)))->sole();
}

function esSmtp(object $test, User $user, array $values = []): Service
{
    $test->actingAs($user)->post(route('projects.services.store', [$test->project, $test->production]), ['kind' => 'external', 'name' => 'mail', 'preset' => 'smtp', 'values' => [
        'SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => 'me', 'SMTP_PASSWORD' => ES_SECRET, 'MAIL_FROM_ADDRESS' => 'me@example.com', ...$values,
    ]])->assertRedirect()->assertSessionHasNoErrors();

    return Service::query()->where('name', 'mail')->sole();
}

test('a secret put on the canvas stays a secret in a field its preset shows', function (string $preset, string $field, array $others): void {
    $row = esVar($this, 'ADMIN_TOKEN', ES_SECRET);
    esPatch($this, $this->developer, $row, ['key' => $field]);

    foreach ($others as $key => [$value, $type]) {
        esVar($this, $key, $value, $type);
    }

    $node = esMove($this, $this->developer, $preset);
    $settings = route('projects.services.show', [$this->project, $this->production, $node, 'settings']);
    $holding = Variable::query()->where('service_id', $node->id)->get()
        ->filter(fn (Variable $variable): bool => str_contains(resolve(VariableStore::class)->plaintext($this->project, $variable), ES_SECRET));

    expect($holding->pluck('key')->all())->toContain($field)
        ->and($holding->every(fn (Variable $variable): bool => $variable->type === VariableType::Secret))->toBeTrue();

    $shown = function () use ($settings, $field): array {
        $response = $this->actingAs($this->developer)->get($settings)->assertOk()->assertDontSee(ES_SECRET, false);

        return collect($response->inertiaProps('panel.settings.external.fields'))->firstWhere('field.key', $field);
    };
    expect($shown())->toMatchArray(['value' => null, 'set' => true])
        ->and($shown()['field']['secret'])->toBeTrue();

    // Saving the other fields keeps it, as the secret it is.
    $values = collect($others)->map(fn (array $other): string => $other[1] === VariableType::Secret ? '' : $other[0])->all();
    $this->actingAs($this->developer)->put(route('projects.services.external.update', [$this->project, $this->production, $node]), ['values' => $values])->assertSessionHasNoErrors();
    expect(esRow($node, $field)->type)->toBe(VariableType::Secret)
        ->and(resolve(VariableStore::class)->plaintext($this->project, esRow($node, $field)))->toBe(ES_SECRET)
        ->and($shown()['value'])->toBeNull();
})->with([
    'publishable key' => ['stripe', 'STRIPE_PUBLISHABLE_KEY', ['STRIPE_SECRET_KEY' => ['sk_test_'.'a1B2c3D4a1B2c3D4a1B2c3D4', VariableType::Secret]]],
    'SMTP username' => ['smtp', 'SMTP_USERNAME', ['SMTP_HOST' => ['smtp.example.com', VariableType::Config], 'SMTP_PORT' => ['587', VariableType::Config], 'MAIL_FROM_ADDRESS' => ['me@example.com', VariableType::Config]]],
]);

test('someone who may reveal the secret gets the preset’s types', function (): void {
    esVar($this, 'STRIPE_SECRET_KEY', 'sk_test_a1B2c3D4a1B2c3D4a1B2c3D4');
    esVar($this, 'STRIPE_PUBLISHABLE_KEY', 'pk_test_a1B2c3D4a1B2c3D4a1B2c3D4');
    $node = esMove($this, $this->owner, 'stripe');

    expect(esRow($node, 'STRIPE_PUBLISHABLE_KEY')->type)->toBe(VariableType::Config)
        ->and(esRow($node, 'STRIPE_SECRET_KEY')->type)->toBe(VariableType::Secret);
});

test('a value that stays a secret isn’t offered to the browser, and the app’s own browser variable stays', function (): void {
    $dsn = 'https://0123456789abcdef0123456789abcdef@o1.ingest.de.sentry.io/42';
    esVar($this, 'SENTRY_DSN', $dsn);
    $browser = esVar($this, 'NEXT_PUBLIC_SENTRY_DSN', $dsn, VariableType::Config);
    $node = esMove($this, $this->developer, 'sentry');

    expect(esRow($node, 'SENTRY_DSN')->type)->toBe(VariableType::Secret)
        ->and(resolve(VariableStore::class)->plaintext($this->project, $browser->refresh()))->toBe($dsn)
        ->and(Variable::query()->where('service_id', $this->api->id)->whereNotNull('connection_id')->pluck('key')->all())
        ->toContain('SENTRY_DSN')->not->toContain('NEXT_PUBLIC_SENTRY_DSN');
});

test('a stored password isn’t kept for another server, port or username', function (array $change): void {
    $node = esSmtp($this, $this->owner);
    $values = ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => 'me', 'SMTP_PASSWORD' => '', 'MAIL_FROM_ADDRESS' => 'me@example.com'];
    $save = fn (array $values) => $this->actingAs($this->owner)->put(route('projects.services.external.update', [$this->project, $this->production, $node]), ['values' => $values]);
    $this->probe->logins = [];

    $save([...$values, ...$change])->assertSessionHasErrors('SMTP_PASSWORD');
    expect($this->probe->logins)->toBe([])
        ->and(resolve(VariableStore::class)->plaintext($this->project, esRow($node, 'SMTP_HOST')))->toBe('smtp.example.com');

    $save([...$values, 'SMTP_HOST' => 'SMTP.example.com', 'MAIL_FROM_ADDRESS' => 'you@example.com'])->assertSessionHasNoErrors();
    $save([...$values, ...$change, 'SMTP_PASSWORD' => 'entered-again'])->assertSessionHasNoErrors();
    expect(array_column($this->probe->logins, 2))->toBe([ES_SECRET, 'entered-again']);
})->with([
    'host' => [['SMTP_HOST' => 'smtp.elsewhere-mail.net']],
    'port' => [['SMTP_PORT' => '2525']],
    'username' => [['SMTP_USERNAME' => 'someone']],
]);

test('a stored password is only sent for someone who may reveal it', function (string $how): void {
    if ($how === 'put on the canvas') {
        esPatch($this, $this->developer, esVar($this, 'ADMIN_TOKEN', ES_SECRET), ['key' => 'SMTP_PASSWORD']);

        foreach (['SMTP_HOST' => 'smtp.elsewhere-mail.net', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => 'me', 'MAIL_FROM_ADDRESS' => 'me@example.com'] as $key => $value) {
            esVar($this, $key, $value, VariableType::Config);
        }

        $node = esMove($this, $this->developer, 'smtp');
    } else {
        // The host is a variable of the service, so it can change without the form.
        $node = esSmtp($this, $this->owner);
        esPatch($this, $this->developer, esRow($node, 'SMTP_HOST'), ['value' => 'smtp.elsewhere-mail.net']);
        $this->probe->logins = [];
        $route = [$this->project, $this->production, $node];
        $how === 'checked again'
            ? $this->actingAs($this->developer)->post(route('projects.services.external.check', $route))->assertSessionHasNoErrors()
            : $this->actingAs($this->developer)->put(route('projects.services.external.update', $route), ['values' => ['SMTP_HOST' => 'smtp.elsewhere-mail.net', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => 'me', 'MAIL_FROM_ADDRESS' => 'me@example.com']])->assertSessionHasNoErrors();
    }

    $instance = ServiceInstance::query()->where('service_id', $node->id)->where('environment_id', $this->production->id)->sole();
    expect($this->probe->logins)->toBe([['smtp.elsewhere-mail.net', '', '']])
        ->and($instance->external_check?->state)->toBe(ExternalCheckState::Passed)
        ->and($instance->external_check?->message)->toContain('login wasn’t checked');

    $this->actingAs($this->owner)->post(route('projects.services.external.check', [$this->project, $this->production, $node]))->assertSessionHasNoErrors();
    expect(end($this->probe->logins))->toBe(['smtp.elsewhere-mail.net', 'me', ES_SECRET]);
})->with(['put on the canvas', 'checked again', 'saved unchanged']);

test('what a service derives from a production secret counts as production’s', function (): void {
    $staging = Environment::query()->create(['team_id' => $this->team->id, 'project_id' => $this->project->id, 'name' => 'staging', 'slug' => 'staging', 'kind' => EnvironmentKind::Persistent, 'network_subnet' => '10.231.60.0/24']);
    Membership::query()->where('team_id', $this->team->id)->where('user_id', $this->developer->id)->sole()
        ->forceFill(['permissions' => [Permission::RevealNonProductionSecrets->value]])->save();
    esVar($this, 'AWS_SECRET_ACCESS_KEY', ES_SECRET);
    $this->actingAs($this->owner)->post(route('projects.services.store', [$this->project, $staging]), ['kind' => 'external', 'name' => 'mail', 'preset' => 'ses', 'values' => [
        'AWS_REGION' => 'eu-west-1', 'AWS_ACCESS_KEY_ID' => 'AKIASTAGINGKEY000001', 'AWS_SECRET_ACCESS_KEY' => ES_SECRET, 'MAIL_FROM_ADDRESS' => 'me@example.com',
    ]])->assertSessionHasNoErrors();
    $node = Service::query()->where('name', 'mail')->sole();

    foreach (['AWS_SECRET_ACCESS_KEY', 'SMTP_PASSWORD', 'SMTP_URL', 'EMAIL_URL'] as $key) {
        expect($this->developer->can('reveal', esRow($node, $key, $staging)))->toBeFalse($key);
    }

    expect($this->developer->can('reveal', esRow($node, 'AWS_ACCESS_KEY_ID', $staging)))->toBeTrue();
});
