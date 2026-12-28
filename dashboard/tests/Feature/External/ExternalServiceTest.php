<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CopyEnvironmentIntent;
use App\Contracts\DnsResolver;
use App\Contracts\SmtpProbe;
use App\Data\Audit\AuditActor;
use App\Enums\AuditAction;
use App\Enums\ConnectionStyle;
use App\Enums\EnvironmentKind;
use App\Enums\External\ExternalCheckState;
use App\Enums\External\ExternalPreviewValues;
use App\Enums\External\SmtpProbeOutcome;
use App\Enums\NodeStatusReason;
use App\Enums\PromotionClass;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditEvent;
use App\Models\Connection;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use App\Queries\CanvasGraph;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\ConfigAsCode\ConfigExporter;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Http\ResolvedTarget;
use App\Services\Promotions\PromotionSnapshots;
use App\Services\Variables\VariableStore;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Projects;

/*
| External services (D159): a node that runs nothing and holds values per
| environment, sealed like secrets and never in props; a read-only check
| gives it a status; connections inject the preset's names; previews get
| staging's values or nothing.
*/

const EX_TOKEN = 'pm-token-never-shown-0123456789';

beforeEach(function (): void {
    Projects::useTestKek();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return $hostname === 'smtp.internal-only.example' ? ['10.0.0.5'] : ['93.184.216.34'];
        }
    });
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
});

function exAdd(object $test, array $payload): Service
{
    $test->actingAs($test->developer)->post(route('projects.services.store', [$test->project, $test->production]), [
        'kind' => 'external', ...$payload,
    ])->assertRedirect()->assertSessionHasNoErrors();

    return Service::query()->where('name', $payload['name'])->sole();
}

function exValue(Service $service, Environment $environment, string $key): ?string
{
    $row = Variable::query()->where('service_id', $service->id)->whereNull('connection_id')->where('key', $key)
        ->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))->first();

    return $row === null ? null : resolve(VariableStore::class)->plaintext($service->project, $row);
}

function exPreviewEnvironment(object $test, string $slug, string $subnet, ?Environment $base = null): Environment
{
    $environment = Environment::query()->create([
        'team_id' => $test->team->id, 'project_id' => $test->project->id, 'name' => $slug, 'slug' => $slug,
        'kind' => EnvironmentKind::Preview, 'base_environment_id' => ($base ?? $test->production)->id, 'network_subnet' => $subnet,
    ]);
    resolve(CopyEnvironmentIntent::class)->handle($base ?? $test->production, $environment);

    return $environment;
}

test('adding Postmark checks the token read only, seals it and keeps it out of every page', function (): void {
    Http::fake(['api.postmarkapp.com/*' => Http::response(['Name' => 'shop'], 200)]);

    // Values are variables: viewers can't add one.
    $this->actingAs($this->viewer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'kind' => 'external', 'name' => 'mail', 'preset' => 'postmark', 'values' => ['POSTMARK_API_TOKEN' => EX_TOKEN, 'MAIL_FROM_ADDRESS' => 'shop@example.com'],
    ])->assertForbidden();

    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'postmark', 'values' => ['POSTMARK_API_TOKEN' => EX_TOKEN, 'MAIL_FROM_ADDRESS' => 'shop@example.com']]);
    $instance = ServiceInstance::query()->where('service_id', $mail->id)->sole();

    Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.postmarkapp.com/server'
        && $request->header('X-Postmark-Server-Token')[0] === EX_TOKEN);

    expect($mail->kind)->toBe(ServiceKind::External)
        ->and($instance->external_check?->state)->toBe(ExternalCheckState::Passed)
        ->and(exValue($mail, $this->production, 'POSTMARK_API_TOKEN'))->toBe(EX_TOKEN)
        ->and(exValue($mail, $this->production, 'SMTP_HOST'))->toBe('smtp.postmarkapp.com')
        ->and(Variable::query()->where('service_id', $mail->id)->where('key', 'POSTMARK_API_TOKEN')->sole()->getRawOriginal('value'))->not->toContain(EX_TOKEN)
        ->and($instance->domains()->exists())->toBeFalse()
        ->and($instance->volumes()->exists())->toBeFalse();

    $event = AuditEvent::query()->where('action', AuditAction::ServiceExternalValuesSaved->value)->sole();
    expect(json_encode($event->meta))->not->toContain(EX_TOKEN)
        ->and($event->meta['fields'])->toContain('POSTMARK_API_TOKEN');

    // The settings page says the token is set, never what it is.
    $this->actingAs($this->developer)->get(route('projects.services.show', [$this->project, $this->production, $mail, 'settings']))
        ->assertOk()
        ->assertDontSee(EX_TOKEN, false)
        ->assertInertia(fn ($page) => $page
            ->where('panel.settings.external.preset', 'postmark')
            ->where('panel.settings.external.fields.0.field.key', 'POSTMARK_API_TOKEN')
            ->where('panel.settings.external.fields.0.set', true)
            ->where('panel.settings.external.fields.0.value', null)
            ->where('panel.settings.external.fields.1.value', 'shop@example.com')
            ->where('panel.settings.external.check.state', 'passed')
            ->where('panel.settings.external.canManage', true));

    // The canvas: "At Postmark", nothing running, no deployments tab.
    $this->actingAs($this->developer)->get(route('projects.canvas', [$this->project, $this->production]))->assertOk()->assertDontSee(EX_TOKEN, false);
    $node = collect(resolve(CanvasGraph::class)->for($this->production->refresh())['nodes'])->firstWhere('slug', 'mail');
    expect($node->status->reason)->toBe(NodeStatusReason::External)
        ->and($node->status->label)->toBe('At Postmark')
        ->and($node->external?->label)->toBe('At Postmark');

    $this->actingAs($this->developer)->get(route('projects.services.show', [$this->project, $this->production, $mail, 'deployments']))
        ->assertRedirect(route('projects.services.show', [$this->project, $this->production, $mail, 'settings']));
});

test('saving keeps a secret left empty, and a refused token shows as the status', function (): void {
    $answer = [['Name' => 'shop'], 200];
    Http::fake(static function () use (&$answer) {
        return Http::response($answer[0], $answer[1]);
    });
    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'postmark', 'values' => ['POSTMARK_API_TOKEN' => EX_TOKEN, 'MAIL_FROM_ADDRESS' => 'shop@example.com']]);
    $update = route('projects.services.external.update', [$this->project, $this->production, $mail]);

    $this->actingAs($this->viewer)->put($update, ['values' => ['MAIL_FROM_ADDRESS' => 'new@example.com']])->assertForbidden();

    $answer = [['ErrorCode' => 10, 'Message' => 'Bad token'], 401];
    $this->actingAs($this->developer)->put($update, ['values' => ['POSTMARK_API_TOKEN' => '', 'MAIL_FROM_ADDRESS' => 'new@example.com']])->assertSessionHasNoErrors();

    $instance = ServiceInstance::query()->where('service_id', $mail->id)->sole();
    expect(exValue($mail, $this->production, 'POSTMARK_API_TOKEN'))->toBe(EX_TOKEN)
        ->and(exValue($mail, $this->production, 'MAIL_FROM_ADDRESS'))->toBe('new@example.com')
        ->and($instance->external_check?->state)->toBe(ExternalCheckState::Failed)
        ->and($instance->external_check?->message)->toContain('Postmark refused the token');

    $node = collect(resolve(CanvasGraph::class)->for($this->production->refresh())['nodes'])->firstWhere('slug', 'mail');
    expect($node->status->reason)->toBe(NodeStatusReason::ExternalCheckFailed);

    // Fields are checked and name the field.
    $this->actingAs($this->developer)->put($update, ['values' => ['MAIL_FROM_ADDRESS' => 'not-an-address']])->assertSessionHasErrors('MAIL_FROM_ADDRESS');

    // "Check again" asks Postmark once more.
    $answer = [['Name' => 'shop'], 200];
    $this->actingAs($this->developer)->post(route('projects.services.external.check', [$this->project, $this->production, $mail]))->assertSessionHasNoErrors();
    expect($instance->refresh()->external_check?->state)->toBe(ExternalCheckState::Passed);
});

test('an SMTP server is checked by a login through the address guard; databases aren’t checked', function (): void {
    $probe = new class implements SmtpProbe
    {
        /** @var list<array{string, int, bool, string}> */
        public array $calls = [];

        public function probe(ResolvedTarget $target, bool $implicitTls, string $username, string $password): SmtpProbeOutcome
        {
            $this->calls[] = [$target->host, $target->port, $implicitTls, $username];

            return $password === 'right' ? SmtpProbeOutcome::Accepted : SmtpProbeOutcome::Refused;
        }
    };
    app()->instance(SmtpProbe::class, $probe);

    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'smtp', 'values' => ['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '465', 'SMTP_USERNAME' => 'me', 'SMTP_PASSWORD' => 'right', 'MAIL_FROM_ADDRESS' => 'me@example.com']]);
    $instance = ServiceInstance::query()->where('service_id', $mail->id)->sole();

    expect($probe->calls)->toBe([['smtp.example.com', 465, true, 'me']])
        ->and($instance->external_check?->state)->toBe(ExternalCheckState::Passed)
        ->and($instance->external_check?->host)->toBe('smtp.example.com');

    // Private addresses never (docs/09 R5): nothing is dialled.
    $this->actingAs($this->developer)->put(route('projects.services.external.update', [$this->project, $this->production, $mail]), ['values' => ['SMTP_HOST' => 'smtp.internal-only.example', 'SMTP_PORT' => '587', 'SMTP_USERNAME' => 'me', 'SMTP_PASSWORD' => 'right', 'MAIL_FROM_ADDRESS' => 'me@example.com']])->assertSessionHasNoErrors();
    expect($probe->calls)->toHaveCount(1)
        ->and($instance->refresh()->external_check?->state)->toBe(ExternalCheckState::Failed);

    Http::fake();
    $db = exAdd($this, ['name' => 'neon', 'preset' => 'postgres', 'values' => ['DATABASE_URL' => 'postgres://shop:pw@ep-1.eu.aws.neon.tech/shop']]);
    $dbInstance = ServiceInstance::query()->where('service_id', $db->id)->sole();
    Http::assertNothingSent();
    expect($dbInstance->external_check?->state)->toBe(ExternalCheckState::NotChecked)
        ->and($dbInstance->external_check?->host)->toBe('ep-1.eu.aws.neon.tech')
        ->and(collect(resolve(CanvasGraph::class)->for($this->production->refresh())['nodes'])->firstWhere('slug', 'neon')->status->label)->toBe('At ep-1.eu.aws.neon.tech');
});

test('a connection injects the preset’s names, the app gets the values, and nothing of it runs', function (): void {
    Http::fake(['*' => Http::response(['object' => 'list', 'data' => []], 200)]);
    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'resend', 'values' => ['RESEND_API_KEY' => 're_live_secret', 'MAIL_FROM_ADDRESS' => 'shop@example.com']]);
    $db = exAdd($this, ['name' => 'neon', 'preset' => 'postgres', 'values' => ['DATABASE_URL' => 'postgres://shop:pw@ep-1.eu.aws.neon.tech:5432/shop']]);
    [$server, $keypair] = Projects::server($this->team);
    $api = Projects::image($this->project, 'api');
    $api->forceFill(['icon' => 'laravel'])->save();

    $preview = fn (Service $to) => $this->actingAs($this->developer)->getJson(route('projects.connections.preview', [$this->project, $this->production, 'from' => $api->public_id, 'to' => $to->public_id]))->assertOk()->json();
    expect($preview($mail)['style'])->toBe('laravel')
        ->and($preview($mail)['styles'])->toBe(['api', 'laravel', 'smtp'])
        ->and($preview($mail)['modes'])->toBe(['private']);

    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $api->public_id, 'to' => $mail->public_id, 'mode' => 'private', 'style' => 'api'])->assertSessionHasNoErrors();
    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $api->public_id, 'to' => $db->public_id, 'mode' => 'private', 'style' => 'laravel'])->assertSessionHasNoErrors();
    // An external service runs elsewhere: it connects to nothing.
    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $mail->public_id, 'to' => $api->public_id, 'mode' => 'private', 'style' => 'url'])->assertSessionHasErrors();

    expect(Connection::query()->where('to_service_id', $mail->id)->sole()->style)->toBe(ConnectionStyle::Api);

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $workloads = collect(Projects::nodeState($server->refresh())['workloads']);
    $env = Projects::openEnv($workloads->sole()['env']['sealed'], $keypair);

    expect($workloads)->toHaveCount(1)
        ->and(Placement::query()->whereIn('service_instance_id', ServiceInstance::query()->whereIn('service_id', [$mail->id, $db->id])->pluck('id'))->exists())->toBeFalse()
        ->and($env['RESEND_API_KEY'])->toBe('re_live_secret')
        ->and($env['AUTH_RESEND_KEY'])->toBe('re_live_secret')
        ->and($env['MAIL_FROM_ADDRESS'])->toBe('shop@example.com')
        ->and($env['DB_CONNECTION'])->toBe('pgsql')
        ->and($env['DB_HOST'])->toBe('ep-1.eu.aws.neon.tech')
        ->and($env['DB_PASSWORD'])->toBe('pw');

    // Nothing to deploy, whatever asks.
    $instance = ServiceInstance::query()->where('service_id', $mail->id)->sole();
    expect(fn () => DeploymentFactory::assertRunsSomething($instance))->toThrow(DomainRuleViolation::class);

    // Values belong to their environment: never promoted.
    $snapshot = resolve(PromotionSnapshots::class)->of($this->project, resolve(CurrentEnvironmentSpec::class)->get($this->production->refresh()));
    expect($snapshot->entries["services.{$mail->public_id}.variables.MAIL_FROM_ADDRESS"]->promotion)->toBe(PromotionClass::Never);
});

test('an optional value left blank reaches no app, nor its cron, instead of an empty variable', function (): void {
    Http::fake(['*' => Http::response([], 200)]);
    $stripe = exAdd($this, ['name' => 'stripe', 'preset' => 'stripe', 'values' => ['STRIPE_SECRET_KEY' => 'sk_test_'.str_repeat('a1B2', 8)]]);
    [$server, $keypair] = Projects::server($this->team);
    $api = Projects::image($this->project, 'api');
    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $api->public_id, 'to' => $stripe->public_id, 'mode' => 'private', 'style' => 'api'])->assertSessionHasNoErrors();
    $this->actingAs($this->developer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'kind' => 'cron', 'name' => 'nightly', 'parentServiceId' => $api->public_id, 'startCommand' => ['sh', '-c', 'true'],
    ])->assertSessionHasNoErrors();

    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $envs = collect(Projects::nodeState($server->refresh())['workloads'])
        ->mapWithKeys(static fn (array $workload): array => [$workload['service'] => Projects::openEnv($workload['env']['sealed'], $keypair)]);
    $cron = Service::query()->where('name', 'nightly')->sole();

    foreach ([$api->public_id, $cron->public_id] as $service) {
        expect($envs[$service]['STRIPE_SECRET_KEY'] ?? null)->toBe('sk_test_'.str_repeat('a1B2', 8))
            ->and($envs[$service])->not->toHaveKey('STRIPE_WEBHOOK_SECRET')
            ->and($envs[$service])->not->toHaveKey('STRIPE_PUBLISHABLE_KEY');
    }
});

test('previews get staging’s values by default, nothing when left out, production’s only by opt-in', function (): void {
    Http::fake(['*' => Http::response(['object' => 'list'], 200)]);
    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'resend', 'values' => ['RESEND_API_KEY' => 're_production', 'MAIL_FROM_ADDRESS' => 'shop@example.com']]);
    $api = Projects::image($this->project, 'api');
    $this->actingAs($this->developer)->post(route('projects.connections.store', [$this->project, $this->production]), ['from' => $api->public_id, 'to' => $mail->public_id, 'mode' => 'private', 'style' => 'api'])->assertSessionHasNoErrors();

    // No staging yet: previews leave it out, and its connection adds nothing there.
    $first = exPreviewEnvironment($this, 'pr-1', '10.231.40.0/24');
    $firstSpec = resolve(CurrentEnvironmentSpec::class)->get($first);
    $firstApi = $firstSpec->service($api->public_id);

    expect(exValue($mail, $first, 'RESEND_API_KEY'))->toBeNull()
        ->and(Variable::query()->where('service_id', $mail->id)->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $first->id))->exists())->toBeFalse()
        ->and(array_map(static fn ($variable): string => $variable->key, $firstApi?->connectionVariables ?? []))->not->toContain('RESEND_API_KEY')
        ->and(collect(resolve(CanvasGraph::class)->for($first)['nodes'])->firstWhere('slug', 'mail')->status->reason)->toBe(NodeStatusReason::ExternalLeftOut)
        ->and(collect(resolve(CanvasGraph::class)->for($first)['edges'])->map(fn ($edge): string => $edge->target.':'.($edge->absent ? 'absent' : 'present'))->all())->toBe([$mail->public_id.':absent']);

    // A staging environment with its own values: previews follow them.
    $staging = Environment::query()->create(['team_id' => $this->team->id, 'project_id' => $this->project->id, 'name' => 'staging', 'slug' => 'staging', 'kind' => EnvironmentKind::Persistent, 'network_subnet' => '10.231.50.0/24']);
    resolve(CopyEnvironmentIntent::class)->handle($this->production, $staging);
    expect(exValue($mail, $staging, 'RESEND_API_KEY'))->toBeNull();

    $this->actingAs($this->developer)->put(route('projects.services.external.update', [$this->project, $staging, $mail]), ['values' => ['RESEND_API_KEY' => 're_staging', 'MAIL_FROM_ADDRESS' => 'staging@example.com']])->assertSessionHasNoErrors();

    $second = exPreviewEnvironment($this, 'pr-2', '10.231.41.0/24');
    $env = resolve(CurrentEnvironmentSpec::class)->get($second);
    $values = collect($env->service($mail->public_id)?->variables ?? [])->mapWithKeys(fn ($variable): array => [$variable->key => $variable->id])->all();
    expect($values)->toHaveKey('RESEND_API_KEY')
        ->and(collect($env->service($api->public_id)?->connectionVariables ?? [])->pluck('key')->all())->toContain('RESEND_API_KEY');

    $previewRow = Variable::query()->where('service_id', $mail->id)->where('key', 'RESEND_API_KEY')->whereHas('targets', static fn (Builder $query) => $query->where('all_previews', true))->sole();
    expect(resolve(VariableStore::class)->plaintext($this->project, $previewRow))->toBe('re_staging');

    // Leave out: the rows for previews go.
    $previews = route('projects.services.external.previews', [$this->project, $this->production, $mail]);
    $this->actingAs($this->viewer)->patch($previews, ['previews' => 'none'])->assertForbidden();
    $this->actingAs($this->developer)->patch($previews, ['previews' => 'none'])->assertSessionHasNoErrors();
    expect(Variable::query()->where('service_id', $mail->id)->whereHas('targets', static fn (Builder $query) => $query->where('all_previews', true))->exists())->toBeFalse()
        ->and($mail->refresh()->source->previews)->toBe(ExternalPreviewValues::None);

    // Production's values: never while production secrets must differ from preview.
    $this->project->forceFill(['settings' => ['productionSecretsMustDiffer' => true]])->save();
    $this->actingAs($this->developer)->patch($previews, ['previews' => 'production'])->assertSessionHasErrors('previews');
    $this->project->forceFill(['settings' => ['productionSecretsMustDiffer' => false]])->save();
    $this->actingAs($this->developer)->patch($previews, ['previews' => 'production'])->assertSessionHasNoErrors();

    $previewRow = Variable::query()->where('service_id', $mail->id)->where('key', 'RESEND_API_KEY')->whereHas('targets', static fn (Builder $query) => $query->where('all_previews', true))->sole();
    expect(resolve(VariableStore::class)->plaintext($this->project, $previewRow))->toBe('re_production');
});

test('a service without values says so, and the config file names its preset but never a value', function (): void {
    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'resend']);
    $node = collect(resolve(CanvasGraph::class)->for($this->production->refresh())['nodes'])->firstWhere('slug', 'mail');

    expect($node->status->reason)->toBe(NodeStatusReason::ExternalMissing);

    $this->actingAs($this->developer)->post(route('projects.services.external.check', [$this->project, $this->production, $mail]))->assertSessionHasErrors('service');

    $exported = json_encode(resolve(ConfigExporter::class)->export($this->project, resolve(CurrentEnvironmentSpec::class)->get($this->production->refresh())));
    expect($exported)->toContain('"external":{"preset":"resend"}')
        ->and($exported)->not->toContain('"scaling"');
});

test('a self-hosted GlitchTip takes a DSN at any host, and GlitchTip itself gets email under the names Django reads (D183)', function (): void {
    Http::fake(['api.postmarkapp.com/*' => Http::response(['Name' => 'shop'], 200)]);
    $dsn = 'https://0123456789abcdef0123456789abcdef@errors.shop.example/1';

    $this->actingAs($this->developer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'kind' => 'external', 'name' => 'errors', 'preset' => 'glitchtip', 'values' => ['SENTRY_DSN' => 'https://errors.shop.example'],
    ])->assertSessionHasErrors();

    $errors = exAdd($this, ['name' => 'errors', 'preset' => 'glitchtip', 'values' => ['SENTRY_DSN' => $dsn]]);
    $mail = exAdd($this, ['name' => 'mail', 'preset' => 'postmark', 'values' => ['POSTMARK_API_TOKEN' => EX_TOKEN, 'MAIL_FROM_ADDRESS' => 'shop@example.com']]);
    $web = Projects::image($this->project, 'web');
    $glitchtip = Projects::image($this->project, 'glitchtip', port: 8000);
    $glitchtip->update(['icon' => 'glitchtip']);

    $preview = fn (Service $from, Service $to) => $this->actingAs($this->developer)->getJson(route('projects.connections.preview', [$this->project, $this->production, 'from' => $from->public_id, 'to' => $to->public_id]))->assertOk()->json();

    expect(exValue($errors, $this->production, 'SENTRY_DSN'))->toBe($dsn)
        ->and(collect($preview($web, $errors)['variables'])->pluck('key')->all())->toContain('SENTRY_DSN', 'NEXT_PUBLIC_SENTRY_DSN')
        ->and($preview($web, $mail)['style'])->toBe('api')
        ->and($preview($glitchtip, $mail)['style'])->toBe('smtp')
        ->and(collect($preview($glitchtip, $mail)['variables'])->pluck('key')->all())->toContain('EMAIL_URL', 'DEFAULT_FROM_EMAIL');
});
